<?php
/** @var array $scriptProperties */
/** @var pdoFetch $pdoFetch */
/** @var modX $modx */
$fqn = $modx->getOption('pdoFetch.class', null, 'pdotools.pdofetch', true);
$path = $modx->getOption('pdofetch_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/', true);
if ($pdoClass = $modx->loadClass($fqn, $path, false, true)) {
    $pdoFetch = new $pdoClass($modx, $scriptProperties);
} else {
    return false;
}
$pdoFetch->addTime('pdoTools loaded');

if (empty($id)) {
    $id = $modx->resource->id;
}
if (!isset($limit) || $limit === '' || $limit === false || $limit === array() || !is_scalar($limit)
    || (is_string($limit) && !is_numeric(trim($limit)))
) {
    $limit = 1;
} else {
    // 0 means unlimited, as everywhere else in pdoTools (#433).
    $limit = (int)$limit;
    if ($limit === 0) {
        $limit = PHP_INT_MAX;
    } elseif ($limit < 0) {
        $limit = 1;
    }
}
if (!isset($outputSeparator)) {
    $outputSeparator = "\n";
}
$fastMode = !empty($fastMode);

$class = 'modResource';
$resource = ($id == $modx->resource->id)
    ? $modx->resource
    : $modx->getObject($class, $id);
if (!$resource) {
    return '';
}

// We need to determine ids of neighbors
$params = $scriptProperties;
$params['select'] = 'id';
$params['limit'] = 0;
if (!empty($parents) && (is_string($parents) || is_array($parents))) {
    if (is_array($parents)) {
        $parents = implode(',', $parents);
    }
    $parents = array_map('trim', explode(',', $parents));
    if (!in_array($resource->parent, $parents)) {
        $parents[] = $resource->parent;
    }
    $key = array_search($resource->parent * -1, $parents);
    if ($key !== false) {
        unset($parents[$key]);
    }
    $params['parents'] = implode(',', $parents);
    $ids = $pdoFetch->getCollection('modResource', [], $params);
    unset($scriptProperties['parents']);
} else {
    $ids = $pdoFetch->getCollection('modResource', ['parent' => $resource->parent], $params);
}
// getCollection may drop rows in checkPermissions, leaving sparse keys.
$ids = array_values((array)$ids);

$found = false;
$prev = $next = [];
foreach ($ids as $v) {
    if ($v['id'] == $id) {
        $found = true;
        continue;
    } elseif (!$found) {
        $prev[] = $v['id'];
    } else {
        $next[] = $v['id'];
        if (count($next) >= $limit) {
            break;
        }
    }
}
$prev = array_splice($prev, $limit * -1);
if (!empty($loop)) {
    // Fill a short side from the opposite end of the sibling list, up
    // to $limit elements, skipping the resource itself and ids that are
    // already selected (#434). With an unlimited (or large) limit the
    // wrap candidates are already present on the opposite side, so
    // nothing is added twice (#433).
    $selectedIds = array_merge($prev, $next);
    if (count($prev) < $limit) {
        $wrapPrev = array();
        for ($i = count($ids) - 1; $i >= 0 && count($prev) + count($wrapPrev) < $limit; $i--) {
            $candidateId = $ids[$i]['id'];
            if ($candidateId == $id || in_array($candidateId, $selectedIds)) {
                continue;
            }
            $wrapPrev[] = $candidateId;
            $selectedIds[] = $candidateId;
        }
        $prev = array_merge(array_reverse($wrapPrev), $prev);
    }
    if (count($next) < $limit) {
        foreach ($ids as $v) {
            if (count($next) >= $limit) {
                break;
            }
            if ($v['id'] == $id || in_array($v['id'], $selectedIds)) {
                continue;
            }
            $next[] = $v['id'];
            $selectedIds[] = $v['id'];
        }
    }
}
$ids = array_merge($prev, $next, [$resource->parent]);
// Ids of everything rendered below, parent included (the "up" row).
$renderedIds = $ids;
$pdoFetch->addTime('Found ids of neighbors: ' . implode(',', $ids));

// Query conditions
$where = [$class . '.id:IN' => $ids];

// Fields to select
$resourceColumns = array_keys($modx->getFieldMeta($class));
if (empty($includeContent) && empty($useWeblinkUrl)) {
    $key = array_search('content', $resourceColumns);
    unset($resourceColumns[$key]);
}
$select = [$class => implode(',', $resourceColumns)];

// Add custom parameters
foreach (['where', 'select'] as $v) {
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

// Default parameters
$default = [
    'class' => $class,
    'where' => json_encode($where),
    'select' => json_encode($select),
    //'groupby' => $class.'.id',
    'sortby' => $class . '.menuindex',
    'sortdir' => 'ASC',
    'return' => 'data',
    'limit' => 0,
    'totalVar' => 'pdoneighbors.total',
];

// Merge all properties and run!
// The internal fetch always needs rows: an explicit &return describes
// the snippet output below, not the internal query.
$scriptProperties['return'] = 'data';
unset($scriptProperties['limit']);
$pdoFetch->addTime('Query parameters ready');
$pdoFetch->setConfig(array_merge($default, $scriptProperties), false);

$rows = $pdoFetch->run();
$prev = array_flip($prev);
$next = array_flip($next);

$return = isset($return) && is_scalar($return) ? strtolower(trim((string)$return)) : 'chunks';
if (!in_array($return, ['chunks', 'data', 'json', 'serialize', 'sql', 'ids'], true)) {
    $return = 'chunks';
}
$output = ['prev' => [], 'up' => [], 'next' => []];
foreach ($rows as $row) {
    if (empty($row['menutitle'])) {
        $row['menutitle'] = $row['pagetitle'];
    }
    if (!empty($useWeblinkUrl) && $row['class_key'] == 'modWebLink') {
        $row['link'] = is_numeric(trim($row['content'], '[]~ '))
            ? $pdoFetch->makeUrl((int)trim($row['content'], '[]~ '), $row)
            : $row['content'];
    } else {
        $row['link'] = $pdoFetch->makeUrl($row['id'], $row);
    }

    if (isset($prev[$row['id']])) {
        if ($return === 'data') {
            $output['prev'][] = $row;
        } else {
            $output['prev'][] = !empty($tplPrev)
                ? $pdoFetch->getChunk($tplPrev, $row, $fastMode)
                : $pdoFetch->getChunk('', $row);
        }
    } elseif (isset($next[$row['id']])) {
        if ($return === 'data') {
            $output['next'][] = $row;
        } else {
            $output['next'][] = !empty($tplNext)
                ? $pdoFetch->getChunk($tplNext, $row, $fastMode)
                : $pdoFetch->getChunk('', $row);
        }
    } else {
        if ($return === 'data') {
            $output['up'][] = $row;
        } else {
            $output['up'][] = !empty($tplUp)
                ? $pdoFetch->getChunk($tplUp, $row, $fastMode)
                : $pdoFetch->getChunk('', $row);
        }
    }
}
$pdoFetch->addTime('Chunks processed');

$log = '';
if ($modx->user->hasSessionContext('mgr') && !empty($showLog)) {
    $log .= '<pre class="pdoNeighborsLog">' . print_r($pdoFetch->getTime(), 1) . '</pre>';
}

if ($return === 'data') {
    // toPlaceholder and toSeparatePlaceholders work independently: both
    // are honoured when given together.
    if (!empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $output);
    }
    if (!empty($toSeparatePlaceholders)) {
        $output['log'] = $log;
        $modx->setPlaceholders($output, $toSeparatePlaceholders);
    }
    if (empty($toPlaceholder) && empty($toSeparatePlaceholders)) {
        return $output;
    }

    return;
}

foreach ($output as &$row) {
    $row = implode($outputSeparator, $row);
}

if ($return === 'json') {
    $encoded = json_encode($output, JSON_INVALID_UTF8_SUBSTITUTE);
    $output = $encoded === false ? '' : $encoded;
} elseif ($return === 'serialize') {
    $output = serialize($output);
} elseif ($return === 'sql') {
    $output = $pdoFetch->getSql();
} elseif ($return === 'ids') {
    $output = implode(',', $renderedIds);
}

// Separate placeholders only make sense for the chunked array form;
// string modes (json/serialize/sql/ids) are final values as-is.
// toPlaceholder and toSeparatePlaceholders work independently: both
// are honoured when given together.
$wholeOutput = $output;
if ($return === 'chunks' && (empty($toSeparatePlaceholders) || !empty($toPlaceholder))) {
    if (!empty($rows) || !empty($wrapIfEmpty)) {
        $wholeOutput = !empty($tplWrapper)
            ? $pdoFetch->getChunk($tplWrapper, $output, $fastMode)
            : $pdoFetch->getChunk('', $output);
        $wholeOutput .= $log;
    } else {
        $wholeOutput = $log;
    }
}

if (!empty($toSeparatePlaceholders) && $return === 'chunks') {
    $separate = $output;
    $separate['log'] = $log;
    $modx->setPlaceholders($separate, $toSeparatePlaceholders);
}
if (!empty($toPlaceholder)) {
    $modx->setPlaceholder($toPlaceholder, $wholeOutput);
} elseif (empty($toSeparatePlaceholders) || $return !== 'chunks') {
    return $wholeOutput;
}
