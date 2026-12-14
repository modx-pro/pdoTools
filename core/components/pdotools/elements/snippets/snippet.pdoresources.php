<?php
/** @var array $scriptProperties */
/** @var modX $modx */
if (isset($parents) && $parents === '') {
    $scriptProperties['parents'] = $modx->resource->id;
}
if (!empty($returnIds)) {
    $scriptProperties['return'] = $return = 'ids';
} elseif (!isset($return)) {
    $scriptProperties['return'] = $return = 'chunks';
}
$return = strtolower(trim((string)$return));
if (isset($scriptProperties['return'])) {
    $scriptProperties['return'] = $return;
}
// Total is needed for the totalVar placeholder in standalone calls (#413,
// like #442 in pdoArchive); an explicit &setTotal=0 still opts out.
if (!isset($scriptProperties['setTotal']) || $scriptProperties['setTotal'] === '') {
    $scriptProperties['setTotal'] = true;
}

// Adding extra parameters into special place so we can put them in a results
/** @var modSnippet $snippet */
$additionalPlaceholders = $properties = [];
if (isset($this) && $this instanceof modSnippet && $this->get('properties')) {
    $properties = $this->get('properties');
}
elseif ($snippet = $modx->getObject('modSnippet', ['name' => 'pdoResources'])) {
    $properties = $snippet->get('properties');
}
if (!empty($properties)) {
    foreach ($scriptProperties as $k => $v) {
        if (!isset($properties[$k])) {
            $additionalPlaceholders[$k] = $v;
        }
    }
}
$scriptProperties['additionalPlaceholders'] = $additionalPlaceholders;

/** @var pdoFetch $pdoFetch */
$fqn = $modx->getOption('pdoFetch.class', null, 'pdotools.pdofetch', true);
$path = $modx->getOption('pdofetch_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/', true);
if ($pdoClass = $modx->loadClass($fqn, $path, false, true)) {
    $pdoFetch = new $pdoClass($modx, $scriptProperties);
} else {
    return false;
}
$pdoFetch->addTime('pdoTools loaded');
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
    $log .= '<pre class="pdoResourcesLog">' . print_r($pdoFetch->getTime(), 1) . '</pre>';
}

// Return output
if (!empty($returnIds)) {
    $modx->setPlaceholder('pdoResources.log', $log);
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
        $wholeOutput = $pdoFetch->getChunk($tplWrapper, array_merge($additionalPlaceholders, ['output' => $wholeOutput]),
            $pdoFetch->config['fastMode']);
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
                $wholeOutput = $pdoFetch->getChunk($tplWrapper, array_merge($additionalPlaceholders, ['output' => $wholeOutput]),
                    $pdoFetch->config['fastMode']);
            }
            $modx->setPlaceholder($toPlaceholder, $wholeOutput);
        }
    }
    if (!$fetchHandledSeparate && !empty($toSeparatePlaceholders)) {
        $separateOutput = is_array($output) ? $output : ['output' => $output];
        $separateOutput['log'] = $log;
        $modx->setPlaceholders($separateOutput, $toSeparatePlaceholders);
    }
    if (!$fetchHandledSeparate && !empty($toPlaceholder)) {
        $modx->setPlaceholder($toPlaceholder, $wholeOutput);
    } elseif (empty($toSeparatePlaceholders)) {
        return $wholeOutput;
    }
}
