<?php
/** @var array $scriptProperties */
/** @var pdoFetch $pdoFetch */
/** @var modX $modx */
if (!empty($returnIds)) {
    $scriptProperties['return'] = $return = 'ids';
} elseif (!isset($return)) {
    $scriptProperties['return'] = $return = 'chunks';
}
$return = strtolower(trim((string)$return));
if (isset($scriptProperties['return'])) {
    $scriptProperties['return'] = $return;
}
$fqn = $modx->getOption('pdoFetch.class', null, 'pdotools.pdofetch', true);
$path = $modx->getOption('pdofetch_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/', true);
if ($pdoClass = $modx->loadClass($fqn, $path, false, true)) {
    $pdoFetch = new $pdoClass($modx, $scriptProperties);
} else {
    return false;
}
$pdoFetch->addTime('pdoTools loaded');

$class = isset($scriptProperties['class']) ? trim((string)$scriptProperties['class']) : 'modUser';
if ($class === '') {
    $class = 'modUser';
}
if ($class !== 'modUser' && (!is_a($class, 'modUser', true) || empty($modx->getFieldMeta($class)))) {
    $safeClass = str_replace(array("\r", "\n"), ' ', $class);
    $modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] pdoUsers: class "' . $safeClass . '" is not a mapped modUser subclass, falling back to modUser');
    $class = 'modUser';
}
unset($scriptProperties['class']);
// Canonicalize the class name and take the alias xPDOQuery uses, so raw
// SQL fragments and select keys match even for case-variant &class values.
$pdoUsersQuery = $modx->newQuery($class);
$class = $pdoUsersQuery->getClass() ?: $class;
$alias = $pdoUsersQuery->getAlias() ?: $class;
$profile = 'modUserProfile';
$member = 'modUserGroupMember';

// Start building "Where" expression
$where = [];
if (empty($showInactive)) {
    $where[$alias . '.active'] = 1;
}
if (empty($showBlocked)) {
    $where[$profile . '.blocked'] = 0;
}

// Add users profiles and groups
$innerJoin = [
    $profile => ['alias' => $profile, 'on' => "$alias.id = $profile.internalKey"],
];

// Filter by users, groups and roles
$tmp = [
    'users' => [
        'class' => $class,
        'name' => 'username',
        'join' => $alias . '.id',
    ],
    'groups' => [
        'class' => 'modUserGroup',
        'name' => 'name',
        'join' => $member . '.user_group',
    ],
    'roles' => [
        'class' => 'modUserGroupRole',
        'name' => 'name',
        'join' => $member . '.role',
    ],
];
$excludeUserIds = [];
foreach ($tmp as $k => $p) {
    if (!empty($$k)) {
        $$k = array_map('trim', explode(',', $$k));
        ${$k . '_in'} = ${$k . '_out'} = $fetch_in = $fetch_out = [];
        foreach ($$k as $v) {
            if (is_numeric($v)) {
                if ($v[0] == '-') {
                    ${$k . '_out'}[] = abs($v);
                } else {
                    ${$k . '_in'}[] = abs($v);
                }
            } else {
                if ($v[0] == '-') {
                    $fetch_out[] = substr($v, 1);
                } else {
                    $fetch_in[] = $v;
                }
            }
        }

        $foundNames = [];
        $lookupFailed = false;
        if (!empty($fetch_in) || !empty($fetch_out)) {
            $fetchInLower = array_map('strtolower', $fetch_in);
            $fetchOutLower = array_map('strtolower', $fetch_out);
            $q = $modx->newQuery($p['class'], [$p['name'] . ':IN' => array_merge($fetch_in, $fetch_out)]);
            $q->select('id,' . $p['name']);
            $tstart = microtime(true);
            if ($q->prepare() && $q->stmt->execute()) {
                $modx->queryTime += microtime(true) - $tstart;
                $modx->executedQueries++;
                while ($row = $q->stmt->fetch(PDO::FETCH_ASSOC)) {
                    $rowNameLower = strtolower((string)$row[$p['name']]);
                    $foundNames[] = $rowNameLower;
                    if (in_array($rowNameLower, $fetchInLower)) {
                        ${$k . '_in'}[] = $row['id'];
                    }
                    if (in_array($rowNameLower, $fetchOutLower)) {
                        ${$k . '_out'}[] = $row['id'];
                    }
                }
            } else {
                $lookupFailed = true;
            }
        }
        $unresolvedNames = [];
        foreach (array_merge($fetch_in, $fetch_out) as $fetchName) {
            if (!in_array(strtolower((string)$fetchName), $foundNames, true) && !in_array($fetchName, $unresolvedNames, true)) {
                $unresolvedNames[] = $fetchName;
            }
        }
        if (!empty($unresolvedNames)) {
            $safeNames = str_replace(array("\r", "\n"), ' ', implode(',', $unresolvedNames));
            $message = $lookupFailed
                ? '[pdoTools] pdoUsers: could not resolve names in &' . $k . ': '
                : '[pdoTools] pdoUsers: unknown name(s) in &' . $k . ': ';
            $modx->log(modX::LOG_LEVEL_ERROR, $message . $safeNames);
            if (!empty($fetch_in) && empty(${$k . '_in'})) {
                // A positive filter that matched nothing must not silently
                // turn into "no filter": force an empty result.
                $where[$alias . '.id:IN'] = [0];
            }
        }

        if (!empty(${$k . '_in'})) {
            $where[$p['join'] . ':IN'] = ${$k . '_in'};
        }
        if (!empty(${$k . '_out'}) && $k === 'users') {
            $where[$p['join'] . ':NOT IN'] = ${$k . '_out'};
        }
        if (!empty(${$k . '_out'}) && $k !== 'users') {
            // A minus on groups/roles excludes the users, not the
            // membership row: collect member ids of the excluded
            // groups/roles and exclude those users below.
            $memberField = substr($p['join'], strpos($p['join'], '.') + 1);
            $q = $modx->newQuery($member, [$memberField . ':IN' => ${$k . '_out'}]);
            $q->select('member');
            $tstart = microtime(true);
            if ($q->prepare() && $q->stmt->execute()) {
                $modx->queryTime += microtime(true) - $tstart;
                $modx->executedQueries++;
                while ($row = $q->stmt->fetch(PDO::FETCH_ASSOC)) {
                    $excludeUserIds[] = $row['member'];
                }
            }
        }
    }
}

// The membership join is only needed for positive group/role filters;
// exclusions are applied by user id above and must not drop users
// without any membership.
if (!empty($groups_in) || !empty($roles_in)) {
    $innerJoin[$member] = ['alias' => $member, 'on' => "$alias.id = $member.member"];
}
if (!empty($excludeUserIds)) {
    // Merge with any &users exclusions already set on the same key.
    $excludeKey = $alias . '.id:NOT IN';
    $existing = isset($where[$excludeKey]) ? (array)$where[$excludeKey] : array();
    $where[$excludeKey] = array_values(array_unique(array_merge($existing, $excludeUserIds)));
}

// Fields to select
$select = [
    $profile => implode(',', array_diff(array_keys($modx->getFieldMeta($profile)), ['sessionid'])),
    $class => implode(',', array_diff(array_keys($modx->getFieldMeta($class)), pdotools::SENSITIVE_USER_FIELDS)),
];

// Add custom parameters
foreach (['where', 'innerJoin', 'select'] as $v) {
    if (!empty($scriptProperties[$v])) {
        $tmp = $scriptProperties[$v];
        if (!is_array($tmp)) {
            $decoded = json_decode($tmp, true);
            if (is_array($decoded)) {
                $tmp = $decoded;
            } elseif ($v === 'select') {
                // Plain field list for the main class, as in pdoResources:
                // either a JSON string scalar or a raw csv string. Anything
                // that cannot start a field list keeps the default select.
                $candidate = is_string($decoded) ? $decoded : (is_string($tmp) ? $tmp : '');
                $tmp = preg_match('/^[A-Za-z_*]/', trim($candidate)) ? [$class => $candidate] : null;
            } else {
                $tmp = $decoded;
            }
        }
        if (is_array($tmp)) {
            $$v = array_merge($$v, $tmp);
        }
    }
    unset($scriptProperties[$v]);
}

// Resource-only parameters have no effect for modUser: do not pass them
// to pdoFetch (includeTVs would log an error there, useWeblinkUrl would
// build links from user ids), warn instead.
foreach (['includeTVs', 'includeTVList', 'includeContent', 'useWeblinkUrl', 'sortbyTV'] as $resourceParam) {
    if (!empty($scriptProperties[$resourceParam])) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] pdoUsers: &' . $resourceParam . ' has no effect for modUser and is ignored');
        unset($scriptProperties[$resourceParam]);
    }
}
$pdoFetch->addTime('Conditions prepared');

$default = [
    'class' => $class,
    'innerJoin' => json_encode($innerJoin),
    'where' => json_encode($where),
    'select' => json_encode($select),
    'groupby' => $alias . '.id',
    'sortby' => $alias . '.id',
    'sortdir' => 'ASC',
    'fastMode' => false,
    'return' => $return,
    'disableConditions' => true,
];

// The registered default sortby is "modUser.id"; normalize it (and the
// subclass form) to the actual FROM alias for custom classes.
if (!empty($scriptProperties['sortby']) && in_array($scriptProperties['sortby'], array('modUser.id', $class . '.id'), true)) {
    $scriptProperties['sortby'] = $alias . '.id';
}
if (!empty($users_in) && (empty($scriptProperties['sortby']) || $scriptProperties['sortby'] == $alias . '.id' || $scriptProperties['sortby'] == 'modUser.id' || $scriptProperties['sortby'] == $class . '.id')) {
    $scriptProperties['sortby'] = "find_in_set(`$alias`.`id`,'" . implode(',', $users_in) . "')";
    $scriptProperties['sortdir'] = '';
}

// Merge all properties and run!
$pdoFetch->addTime('Query parameters ready');
$pdoFetch->setConfig(array_merge($default, $scriptProperties), false);
// Snapshot separate-placeholder keys so the whole rebuild below only
// uses pieces from this call, not stale ones from earlier calls (#431).
$separateKeysBefore = array();
if (!empty($toSeparatePlaceholders)) {
    foreach (array_keys($modx->placeholders) as $existingKey) {
        if (strpos($existingKey, $toSeparatePlaceholders) === 0) {
            $separateKeysBefore[$existingKey] = true;
        }
    }
}
$output = $pdoFetch->run();

$log = '';
if ($modx->user->hasSessionContext('mgr') && !empty($showLog)) {
    $log .= '<pre class="pdoUsersLog">' . print_r($pdoFetch->getTime(), 1) . '</pre>';
}

// Return output
if (!empty($returnIds)) {
    $modx->setPlaceholder('pdoUsers.log', $log);
    if (!empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $output);
    } else {
        return $output;
    }
} elseif ($return === 'data') {
    // Placeholders work independently in data mode too (#431).
    if (!empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $output);
    }
    if (!empty($toSeparatePlaceholders)) {
        $separateOutput = (array)$output;
        $separateOutput['log'] = $log;
        $modx->setPlaceholders($separateOutput, $toSeparatePlaceholders);
    }
    if (empty($toPlaceholder) && empty($toSeparatePlaceholders)) {
        return $output;
    }
} else {
    // toPlaceholder and toSeparatePlaceholders are independent (#431):
    // the whole output keeps its log suffix and wrapper, the separate
    // pieces are the unwrapped per-key values. When pdoFetch already
    // consumed toSeparatePlaceholders it returned '' with every
    // placeholder set: do not overwrite them with the empty string.
    $fetchHandledSeparate = ($output === '' && !empty($toSeparatePlaceholders));
    $wholeOutput = is_array($output) ? $output : $output . $log;
    if (!empty($tplWrapper) && (!empty($wrapIfEmpty) || !empty($wholeOutput))) {
        $wholeOutput = $pdoFetch->getChunk($tplWrapper, ['output' => $wholeOutput], $pdoFetch->config['fastMode']);
    }

    if ($fetchHandledSeparate) {
        // pdoFetch set the separate placeholders (and an unwrapped whole
        // one): give the separate set its log key and rebuild the whole
        // output from the pieces so wrapper/log semantics match the
        // whole-only path.
        $modx->setPlaceholder($toSeparatePlaceholders . 'log', $log);
        if (!empty($toPlaceholder)) {
            $pieces = array();
            foreach ($modx->placeholders as $placeholderKey => $placeholderValue) {
                if (strpos($placeholderKey, $toSeparatePlaceholders) === 0 && !isset($separateKeysBefore[$placeholderKey])) {
                    $pieceIndex = substr($placeholderKey, strlen($toSeparatePlaceholders));
                    if (is_numeric($pieceIndex)) {
                        $pieces[(int)$pieceIndex] = $placeholderValue;
                    }
                }
            }
            ksort($pieces);
            $wholeOutput = implode($pdoFetch->config['outputSeparator'], $pieces) . $log;
            if (!empty($tplWrapper) && (!empty($wrapIfEmpty) || !empty($wholeOutput))) {
                $wholeOutput = $pdoFetch->getChunk($tplWrapper, ['output' => $wholeOutput], $pdoFetch->config['fastMode']);
            }
            $modx->setPlaceholder($toPlaceholder, $wholeOutput);
        }
    }
    if (!$fetchHandledSeparate && !empty($toSeparatePlaceholders)) {
        $separateOutput = (array)$output;
        $separateOutput['log'] = $log;
        $modx->setPlaceholders($separateOutput, $toSeparatePlaceholders);
    }
    if (!$fetchHandledSeparate && !empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $wholeOutput);
    } elseif (empty($toSeparatePlaceholders)) {
        return $wholeOutput;
    }
}