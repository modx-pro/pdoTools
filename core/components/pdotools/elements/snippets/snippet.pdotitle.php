<?php
/** @var array $scriptProperties */
/** @var modX $modx */
if (empty($outputSeparator)) {
    $outputSeparator = ' / ';
}
if (empty($titleField)) {
    $titleField = 'longtitle';
}
if (!isset($pageVarKey)) {
    $pageVarKey = 'page';
}
if (!isset($queryVarKey)) {
    $queryVarKey = 'query';
}
// Non-string key properties (array passed as a snippet property) would
// raise "Array to string conversion" at $_GET[$key] lookups; fall back.
if (!is_string($pageVarKey) || $pageVarKey === '') {
    $pageVarKey = 'page';
}
if (!is_string($queryVarKey) || $queryVarKey === '') {
    $queryVarKey = 'query';
}
if (empty($tplPages)) {
    $tplPages = '@INLINE [[%pdopage_page]] [[+page]] [[%pdopage_from]] [[+pageCount]]';
}
if (empty($tplSearch)) {
    $tplSearch = '@INLINE «[[+' . $queryVarKey . ']]»';
}
if (empty($minQuery)) {
    $minQuery = 3;
}
if (empty($id)) {
    $id = $modx->resource->id;
}
if (empty($cacheKey)) {
    $cacheKey = 'title_crumbs';
}
if (!isset($cacheTime)) {
    $cacheTime = 0;
}
/** @var pdoTools $pdoTools */
$fqn = $modx->getOption('pdoTools.class', null, 'pdotools.pdotools', true);
$path = $modx->getOption('pdotools_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/', true);
if ($pdoClass = $modx->loadClass($fqn, $path, false, true)) {
    $pdoTools = new $pdoClass($modx, $scriptProperties);
} else {
    return false;
}
$modx->lexicon->load('pdotools:pdopage');

/** @var modResource $resource */
$resource = ($id == $modx->resource->id)
    ? $modx->resource
    : $modx->getObject('modResource', $id);
if (!$resource) {
    return '';
}

$title = [];
$pagetitle = trim($resource->get($titleField));
if (empty($pagetitle)) {
    $pagetitle = $resource->get('pagetitle');
}

// Add search request if exists
// Array parameters (?query[]=x) would TypeError in mb_strlen/stripTags on
// PHP 8; only scalar values are a search request (#520).
$searchQuery = !empty($_GET[$queryVarKey]) && is_scalar($_GET[$queryVarKey])
    ? (string)$_GET[$queryVarKey]
    : '';
$charset = $modx->getOption('modx_charset', null, 'UTF-8') ?: 'UTF-8';
$searchLength = function_exists('mb_strlen')
    ? mb_strlen($searchQuery, $charset)
    : strlen($searchQuery);
if ($searchQuery !== '' && $searchLength >= $minQuery && !empty($tplSearch)) {
    // stripTags removes tags but not quotes: escape for attribute contexts
    // in custom tplSearch templates (default «…» text context is unaffected
    // visually).
    $searchValue = htmlspecialchars($modx->stripTags($searchQuery), ENT_QUOTES | ENT_SUBSTITUTE, $charset);
    $pagetitle .= ' ' . $pdoTools->getChunk($tplSearch, [
            $queryVarKey => $searchValue,
            'query' => $searchValue,
            // Legacy placeholder kept for custom tplSearch templates.
            'mse2_query' => $searchValue,
        ]);
}
$title[] = $pagetitle;

// Add pagination if exists
if (!empty($_GET[$pageVarKey]) && is_scalar($_GET[$pageVarKey]) && !empty($tplPages)) {
    $totalPlaceholder = !empty($totalVar) ? $totalVar : 'total';
    $total = max(0, !empty($total) ? (int)$total : (int)$modx->getPlaceholder($totalPlaceholder, 0));
    $limit = max(0, !empty($limit) ? (int)$limit : 3);
    $offset = max(0, !empty($offset) ? (int)$offset : 0);
    $pageCountPlaceholder = $modx->getPlaceholder(!empty($pageCountVar) ? $pageCountVar : 'pageCount', null);
    $pageCount = is_numeric($pageCountPlaceholder)
        ? max(0, (int)$pageCountPlaceholder)
        : ($limit > 0 && $total > 0 ? (int)ceil(max(0, $total - $offset) / $limit) : 0);
    $title[] = $pdoTools->getChunk($tplPages, [
        'page' => (int)$_GET[$pageVarKey],
        'total' => $total,
        'limit' => $limit,
        'offset' => $offset,
        'pageCount' => $pageCount,
    ]);
}

// Pagination-only properties must not leak into the pdoCrumbs call
// below (its own limit/offset semantics differ).
unset($scriptProperties['total'], $scriptProperties['offset'], $scriptProperties['totalVar'], $scriptProperties['pageCountVar']);

// Add parents
$cacheKey = $resource->getCacheKey() . '/' . $cacheKey;
$cacheOptions = ['cache_key' => $modx->getOption('cache_resource_key', null, 'resource')];
$crumbs = '';
if (empty($cache) || !$crumbs = $modx->cacheManager->get($cacheKey, $cacheOptions)) {
    $crumbs = $pdoTools->runSnippet('pdoCrumbs', array_merge(
        [
            'to' => $resource->id,
            'outputSeparator' => $outputSeparator,
            'showHome' => 0,
            'showAtHome' => 0,
            'showCurrent' => 0,
            'direction' => 'rtl',
            'tpl' => '@INLINE [[+menutitle]]',
            'tplCurrent' => '@INLINE [[+menutitle]]',
            'tplWrapper' => '@INLINE [[+output]]',
            'tplMax' => '',
            'tplHome' => '',
        ], $scriptProperties
    ));
}
if (!empty($crumbs)) {
    if (!empty($cache)) {
        $modx->cacheManager->set($cacheKey, $crumbs, $cacheTime, $cacheOptions);
    }
    $title[] = $crumbs;
}

if (!empty($registerJs)) {
    $config = [
        'separator' => $outputSeparator,
        'tpl' => str_replace(['[[+', ']]'], ['{', '}'], $pdoTools->getChunk($tplPages)),
    ];
    /** @noinspection Annotator */
    $modx->regClientStartupScript('<script>pdoTitle = ' . json_encode($config) . ';</script>',
        true);
}

return implode($outputSeparator, $title);