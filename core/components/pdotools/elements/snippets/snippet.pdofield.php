<?php
/** @var array $scriptProperties */
/** @var modX $modx */
if (!empty($input)) {
    $id = $input;
}
if (!isset($default)) {
    $default = '';
}
if (!isset($output)) {
    $output = '';
}
$class = $modx->getOption('class', $scriptProperties, 'modResource', true);
$isResource = $class == 'modResource' || in_array($class, $modx->getDescendants('modResource'));

if (empty($field)) {
    $field = 'pagetitle';
}
$top = isset($top) ? (int)$top : 0;
$topLevel = isset($topLevel) ? (int)$topLevel : 0;
if (!empty($options)) {
    $options = trim($options);
    if ($options[0] == '{') {
        $tmp = json_decode($options, true);
        if (is_array($tmp)) {
            extract($tmp);
            $scriptProperties = array_merge($scriptProperties, $tmp);
        }
    } else {
        $field = $options;
    }
}
if (empty($id)) {
    if (!empty($modx->resource)) {
        $id = $modx->resource->id;
    } else {
        return 'You must specify an id of ' . $class;
    }
}
if (!isset($context)) {
    $context = '';
}

// Gets the parent from root of context, if specified
if ($isResource && $id && ($top || $topLevel || !empty($ultimate))) {
    // Select needed context for parents functionality
    if (empty($context)) {
        $q = $modx->newQuery($class, $id);
        $q->select('context_key');
        $tstart = microtime(true);
        if ($q->prepare() && $q->stmt->execute()) {
            $modx->queryTime += microtime(true) - $tstart;
            $modx->executedQueries++;
            $context = $q->stmt->fetch(PDO::FETCH_COLUMN);
        }
    }
    // Original pdoField logic
    if (empty($ultimate)) {
        if ($topLevel) {
            $pids = $modx->getChildIds(0, $topLevel, ['context' => $context]);
            $pid = $id;
            $visited = array($pid => true);
            while (true) {
                $tmp = $modx->getParentIds($pid, 1, ['context' => $context]);
                if (!$pid = current($tmp)) {
                    break;
                } elseif (in_array($pid, $pids)) {
                    $id = $pid;
                    break;
                }
                // A parent cycle must not spin forever.
                if (isset($visited[$pid])) {
                    break;
                }
                $visited[$pid] = true;
            }
        } elseif ($top) {
            $pid = $id;
            $visited = array($pid => true);
            for ($i = 1; $i <= $top; $i++) {
                $tmp = $modx->getParentIds($pid, 1, ['context' => $context]);
                if (!$pid = current($tmp)) {
                    break;
                }
                if (isset($visited[$pid])) {
                    break;
                }
                $visited[$pid] = true;
                $id = $pid;
            }
        }
    }
    // UltimateParent logic
    // https://github.com/splittingred/UltimateParent/blob/develop/core/components/ultimateparent/snippet.ultimateparent.php
    elseif ($id != $top) {
        // In this branch &top historically means an ancestor id boundary,
        // while everywhere else it is a step count (#439). Keep the
        // boundary meaning only when the value really is an ancestor id;
        // otherwise treat it as steps, exactly like the non-ultimate branch.
        $ancestorIds = $top > 0
            ? $modx->getParentIds($id, 1000000, ['context' => $context])
            : array();
        $topIsAncestorId = $top > 0 && in_array($top, $ancestorIds);
        if (!$topIsAncestorId && empty($topLevel)) {
            $pid = $id;
            $steps = $top > 0 ? $top : PHP_INT_MAX;
            $visited = array($pid => true);
            for ($i = 1; $i <= $steps; $i++) {
                $tmp = $modx->getParentIds($pid, 1, ['context' => $context]);
                if (!$pid = current($tmp)) {
                    break;
                }
                // A parent cycle must not spin forever.
                if (isset($visited[$pid])) {
                    break;
                }
                $visited[$pid] = true;
                $id = $pid;
            }
        } else {
            $pid = $id;
            $pids = $modx->getParentIds($id, 10, ['context' => $context]);
            if (!$topLevel || count($pids) >= $topLevel) {
                $visited = array($pid => true);
                while ($parentIds = $modx->getParentIds($id, 1, ['context' => $context])) {
                    $pid = array_pop($parentIds);
                    if ($pid == $top || isset($visited[$pid])) {
                        break;
                    }
                    $visited[$pid] = true;
                    $id = $pid;
                    $parentIds = $modx->getParentIds($id, 10, ['context' => $context]);
                    if ($topLevel && count($parentIds) < $topLevel) {
                        break;
                    }
                }
            }
        }
    }
}

/** @var pdoFetch $pdoFetch */
$fqn = $modx->getOption('pdoFetch.class', null, 'pdotools.pdofetch', true);
$path = $modx->getOption('pdofetch_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/', true);
if ($pdoClass = $modx->loadClass($fqn, $path, false, true)) {
    $pdoFetch = new $pdoClass($modx, $scriptProperties);
} else {
    return false;
}
$pdoFetch->addTime('pdoTools loaded');

$where = [$class . '.id' => $id];
// Add custom parameters
foreach (array('where') as $v) {
    if (!empty($scriptProperties[$v])) {
        $tmp = $scriptProperties[$v];
        if (!is_array($tmp)) {
            $tmp = json_decode($tmp, true);
        }
        if (is_array($tmp)) {
            $$v = array_merge($$v, $tmp);
        }
    }
    unset($scriptProperties[$v]);
}
$pdoFetch->addTime('Conditions prepared');

// Fields to select
$resourceColumns = array_keys($modx->getFieldMeta($class));
// TV names are case-sensitive identifiers whose lookup depends on the
// name column collation: resolve the actual stored name first (once,
// case-insensitively), then fetch with that exact name. A lowercase
// copy is used only for resource column checks and row key matching.
$resolveTvName = function ($name) use ($modx) {
    if (!is_string($name) || $name === '') {
        return $name;
    }
    $query = $modx->newQuery('modTemplateVar');
    $query->select('name');
    $query->limit(1);
    $query->where('LOWER(name) = ' . $modx->quote(strtolower($name)));
    if ($query->prepare() && $query->stmt->execute()) {
        $row = $query->stmt->fetch(PDO::FETCH_ASSOC);
        if ($row && !empty($row['name'])) {
            return $row['name'];
        }
    }

    return $name;
};

$fieldLower = strtolower((string)$field);
$defaultLower = !empty($default) ? strtolower((string)$default) : '';
if (in_array($fieldLower, $resourceColumns)) {
    $scriptProperties['select'] = [$class => $fieldLower];
    $scriptProperties['includeTVs'] = '';
} elseif ($isResource) {
    $scriptProperties['select'] = [$class => 'id'];
    $scriptProperties['includeTVs'] = $resolveTvName($field);
}
// Additional default field
if (!empty($default)) {
    if (in_array($defaultLower, $resourceColumns)) {
        $scriptProperties['select'][$class] .= ',' . $defaultLower;
    } elseif ($isResource) {
        $scriptProperties['includeTVs'] = empty($scriptProperties['includeTVs'])
            ? $resolveTvName($default)
            : $scriptProperties['includeTVs'] . ',' . $resolveTvName($default);
    }
}

$scriptProperties['disableConditions'] = true;
if ($row = $pdoFetch->getObject($class, $where, $scriptProperties)) {
    foreach ($row as $k => $v) {
        if (strtolower($k) == $fieldLower && $v != '') {
            $output = $v;
            break;
        }
    }

    if (empty($output) && !empty($default)) {
        foreach ($row as $k => $v) {
            if (strtolower($k) == $defaultLower && $v != '') {
                $output = $v;
                break;
            }
        }
    }
}

if (!empty($toPlaceholder)) {
    $modx->setPlaceholder($toPlaceholder, $output);
} else {
    return $output;
}