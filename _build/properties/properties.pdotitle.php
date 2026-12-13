<?php

$properties = array();

$tmp = array(

    'id' => array(
        'type' => 'numberfield',
        'value' => 0,
    ),
    'exclude' => array(
        'type' => 'textfield',
        'value' => '',
    ),
    'limit' => array(
        'type' => 'numberfield',
        'value' => 3,
        'desc' => 'pdotools_prop_title_limit',
    ),
    'total' => array(
        'type' => 'numberfield',
        'value' => 0,
    ),
    'offset' => array(
        'type' => 'numberfield',
        'value' => 0,
    ),
    'totalVar' => array(
        'type' => 'textfield',
        'value' => 'total',
    ),
    'pageCountVar' => array(
        'type' => 'textfield',
        'value' => 'pageCount',
    ),
    'titleField' => array(
        'type' => 'textfield',
        'value' => 'longtitle',
    ),

    'cache' => array(
        'type' => 'numberfield',
        'value' => false,
        'desc' => 'pdotools_prop_title_cache',
    ),
    'cacheTime' => array(
        'type' => 'numberfield',
        'value' => 0,
    ),

    'tplPages' => array(
        'type' => 'textfield',
        'value' => '@INLINE [[%pdopage_page]] [[+page]] [[%pdopage_from]] [[+pageCount]]',
    ),
    'pageVarKey' => array(
        'type' => 'textfield',
        'value' => 'page',
    ),

    'tplSearch' => array(
        'type' => 'textfield',
        // Empty: the snippet builds the default from queryVarKey.
        'value' => '',
    ),
    'queryVarKey' => array(
        'type' => 'textfield',
        'value' => 'query',
    ),
    'minQuery' => array(
        'type' => 'numberfield',
        'value' => 3,
    ),

    'outputSeparator' => array(
        'type' => 'textfield',
        'value' => ' / ',
        'desc' => 'pdotools_prop_title_outputSeparator',
    ),

    'registerJs' => array(
        'type' => 'combo-boolean',
        'value' => false,
    ),
    'cacheKey' => array(
        'type' => 'textfield',
        'value' => '',
    ),
    'disableMS2' => array(
        'type' => 'combo-boolean',
        'value' => false,
    ),
);

foreach ($tmp as $k => $v) {
    $properties[] = array_merge(array(
        'name' => $k,
        'desc' => 'pdotools_prop_' . $k,
        'lexicon' => 'pdotools:properties',
    ), $v);
}

return $properties;
