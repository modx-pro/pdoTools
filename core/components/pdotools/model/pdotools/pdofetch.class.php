<?php

if (!class_exists('pdoTools')) {
    require_once 'pdotools.class.php';
}

class pdoFetch extends pdoTools
{
    /** @var string $pk Primary key of class */
    protected $pk;
    /** @var array $ancestry Array with ancestors of class */
    protected $ancestry = array();
    /** @var xPDOQuery $query */
    protected $query;
    /** @var array $aliases Array with aliases of classes */
    public $aliases;
    /** @var boolean $warnedPrepareTvAll Whether the prepareTVs/processTVs=1 without includeTVs case was already logged in this process */
    private static $warnedPrepareTvAll = false;
    /** @var boolean $warnedSensitiveUserSelect Whether the sensitive modUser select cleanup was already logged in this process */
    private static $warnedSensitiveUserSelect = false;
    /** @var string|null $modUserTableName Cached modUser table name */
    protected $modUserTableName;
    /** @var boolean $warnedSetTotal Whether the total-count failure was already logged in this process */
    private static $warnedSetTotal = false;
    /** @var boolean $warnedSortFallback Whether an unusable sort field was already logged in this process */
    private static $warnedSortFallback = false;
    /** @var boolean $warnedSortbyJson Whether invalid sortby JSON was already logged in this process */
    private static $warnedSortbyJson = false;
    /** @var boolean $warnedSortbyAlias Whether a {field, direction} sortby entry was already logged in this process */
    private static $warnedSortbyAlias = false;
    /** @var boolean $warnedTvFiltersName Whether a malformed tvFilters name was already logged in this process */
    private static $warnedTvFiltersName = false;


    /**
     * {@inheritdoc}
     */
    public function setConfig(array $config = array(), $clean_timings = true)
    {
        parent::setConfig(
            array_merge(array(
                'class' => 'modResource',
                'limit' => 10,
                'sortby' => '',
                'sortdir' => '',
                'groupby' => '',
                'totalVar' => 'total',
                'setTotal' => false,
                'tpl' => '',
                'return' => 'chunks',    // chunks, data, sql or ids

                'select' => '',
                'leftJoin' => '',
                'rightJoin' => '',
                'innerJoin' => '',

                'includeTVs' => '',
                'tvPrefix' => '',
                'tvsJoin' => array(),
                'tvsSelect' => array(),

                'tvFiltersAndDelimiter' => ',',
                'tvFiltersOrDelimiter' => '||',

                'additionalPlaceholders' => '',
                'useWeblinkUrl' => false,
            ), $config),
            $clean_timings);

        if (empty($this->config['class'])) {
            $this->config['class'] = 'modResource';
        }
        $this->loadModels();
        $this->ancestry = $this->modx->getAncestry($this->config['class']);
        $pk = $this->modx->getPK($this->config['class']);
        $this->pk = is_array($pk)
            ? implode(',', $pk)
            : $pk;
        $this->idx = $this->getStartIdx();
    }


    /**
     * Main method for query processing and fetching rows
     * It can return string with SQL query, array or raw rows or processed HTML chunks
     *
     * @return array|bool|string
     */
    public function run()
    {
        if (isset($this->config['return']) && strtolower((string)$this->config['return']) === 'tpl' && !self::$warnedReturnTpl) {
            self::$warnedReturnTpl = true;
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] return=tpl is a deprecated alias of return=chunks and will be removed in a future version.');
        }
        $this->makeQuery();
        $this->addTVFilters();
        $this->addTVs();
        $this->addJoins();
        $this->addGrouping();
        $this->addSelects();
        $this->addWhere();
        $this->addSort();
        $this->prepareQuery();

        $output = '';
        if (strtolower($this->config['return']) == 'sql') {
            $this->addTime('Returning raw sql query');
            $output = $this->query->toSQL();
        } else {
            $this->modx->exec('SET SQL_BIG_SELECTS = 1');
            $this->addTime('SQL prepared <small>"' . $this->query->toSQL() . '"</small>');
            $tstart = microtime(true);
            if ($this->query->stmt->execute()) {
                $this->modx->queryTime += microtime(true) - $tstart;
                $this->modx->executedQueries++;
                $this->addTime('SQL executed', microtime(true) - $tstart);

                $rows = $this->query->stmt->fetchAll(PDO::FETCH_ASSOC);
                $this->setTotal(count($rows));
                $this->addTime('Rows fetched');
                $rows = $this->checkPermissions($rows);
                $rows = $this->cleanJoinedUserFields($rows);
                // An empty includeContent must also drop the column from
                // data-like results, not only from the select list: with
                // useWeblinkUrl on it is selected for link building but
                // must not leak into data/json output (#444).
                $returnMode = strtolower((string)($this->config['return'] ?? ''));
                if (isset($this->config['includeContent']) && empty($this->config['includeContent'])
                    && !in_array($returnMode, array('', 'chunks', 'tpl'), true)
                ) {
                    foreach ($rows as $rowKey => $row) {
                        // Weblink rows keep content: link building below
                        // (and in snippets) resolves the target from it.
                        if (is_array($row) && (!isset($row['class_key']) || $row['class_key'] !== 'modWebLink')) {
                            unset($rows[$rowKey]['content']);
                        }
                    }
                }
                $this->count = count($rows);

                if (strtolower($this->config['return']) == 'ids') {
                    $ids = array();
                    foreach ($rows as $row) {
                        $ids[] = $row[$this->pk];
                    }
                    $output = implode(',', $ids);
                } elseif (strtolower($this->config['return']) == 'data') {
                    $rows = $this->prepareRows($rows);
                    $this->addTime('Returning raw data');
                    $output = &$rows;
                } elseif (strtolower($this->config['return']) == 'json') {
                    $rows = $this->prepareRows($rows);
                    $this->addTime('Returning raw data as JSON string');
                    $output = json_encode($rows);
                } elseif (strtolower($this->config['return']) == 'serialize') {
                    $rows = $this->prepareRows($rows);
                    $this->addTime('Returning raw data as serialized string');
                    $output = serialize($rows);
                } else {
                    $rows = $this->prepareRows($rows);
                    $time = microtime(true);
                    $output = array();
                    foreach ($rows as $row) {
                        if (!empty($this->config['additionalPlaceholders'])) {
                            $row = array_merge($this->config['additionalPlaceholders'], $row);
                        }
                        $row['idx'] = $this->idx++;

                        // Add placeholder [[+link]] if specified
                        if (!empty($this->config['useWeblinkUrl'])) {
                            if (!isset($row['context_key'])) {
                                $row['context_key'] = '';
                            }
                            if (isset($row['class_key']) && ($row['class_key'] == 'modWebLink')) {
                                $row['link'] = isset($row['content']) && is_numeric(trim($row['content'], '[]~ '))
                                    ? $this->makeUrl((int)trim($row['content'], '[]~ '), $row)
                                    : (isset($row['content']) ? $row['content'] : '');
                            } else {
                                $row['link'] = $this->makeUrl($row['id'], $row);
                            }
                        } elseif (!isset($row['link'])) {
                            $row['link'] = '';
                        }

                        $tpl = $this->defineChunk($row);
                        if (empty($tpl)) {
                            $output[] = '<pre>' . $this->getChunk('', $row) . '</pre>';
                        } else {
                            $output[] = $this->getChunk($tpl, $row, $this->config['fastMode']);
                        }
                    }
                    $this->addTime('Returning processed chunks', microtime(true) - $time);

                    if (!empty($this->config['toSeparatePlaceholders'])) {
                        $this->modx->setPlaceholders($output, $this->config['toSeparatePlaceholders']);
                        if (!empty($this->config['toPlaceholder'])) {
                            $this->modx->setPlaceholder($this->config['toPlaceholder'],
                                implode($this->config['outputSeparator'], $output));
                        }
                        $output = '';
                    } else {
                        $output = implode($this->config['outputSeparator'], $output);
                    }
                }
            } else {
                $this->modx->log(modX::LOG_LEVEL_INFO, '[pdoTools] ' . $this->query->toSQL());
                $errors = $this->query->stmt->errorInfo();
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] Error ' . $errors[0] . ': ' . $errors[2]);
                $this->addTime('Could not process query, error #' . $errors[1] . ': ' . $errors[2]);
            }
        }

        return $output;
    }


    /**
     * SQL text of the current query, if one was built.
     *
     * @return string
     */
    public function getSql()
    {
        return $this->query ? $this->query->toSQL() : '';
    }


    /**
     * Create object with xPDOQuery
     */
    public function makeQuery()
    {
        $time = microtime(true);
        $this->query = $this->modx->newQuery($this->config['class']);
        $this->addTime('xPDO query object created', microtime(true) - $time);
    }


    /**
     * Adds where and having conditions
     */
    public function addWhere()
    {
        $time = microtime(true);
        $where = array();
        if (!empty($this->config['where'])) {
            $tmp = $this->config['where'];
            if (is_string($tmp) && ($tmp[0] == '{' || $tmp[0] == '[')) {
                $tmp = json_decode($tmp, true);
            }
            if (!is_array($tmp)) {
                $tmp = array($tmp);
            }
            $where = $this->replaceTVCondition($tmp);
        }
        $where = $this->additionalConditions($where);
        if (!empty($where)) {
            $this->query->where($where);
            $condition = array();
            foreach ($where as $k => $v) {
                if (is_array($v)) {
                    if (isset($v[0])) {
                        $condition[] = is_array($v) ? $k . '(' . implode(',', $v) . ')' : $k . '=' . $v;
                    } else {
                        foreach ($v as $k2 => $v2) {
                            $condition[] = is_array($v2) ? $k2 . '(' . implode(',', $v2) . ')' : $k2 . '=' . $v2;
                        }
                    }
                } else {
                    $condition[] = $k . '=' . $v;
                }
            }
            $this->addTime('Added where condition: <b>' . implode(', ', $condition) . '</b>', microtime(true) - $time);
        }
        $time = microtime(true);
        if (!empty($this->config['having'])) {
            $tmp = $this->config['having'];
            if (is_string($tmp) && ($tmp[0] == '{' || $tmp[0] == '[')) {
                $tmp = json_decode($tmp, true);
            }
            if (!is_array($tmp)) {
                $tmp = array($tmp);
            }
            $having = $this->replaceTVCondition($tmp);
            $this->query->having($having);

            $condition = array();
            foreach ($having as $k => $v) {
                if (is_array($v)) {
                    $condition[] = $k . '(' . implode(',', $v) . ')';
                } else {
                    $condition[] = $k . '=' . $v;
                }
            }
            $this->addTime('Added having condition: <b>' . implode(', ', $condition) . '</b>', microtime(true) - $time);
        }
    }


    /**
     * Set "total" placeholder for pagination.
     *
     * @param int|null $fetched Number of fetched rows, when known. A result
     * that fits into the requested page needs no second query: its total is
     * offset + fetched.
     */
    public function setTotal($fetched = null)
    {
        if ($this->config['setTotal'] && !in_array(strtolower((string)$this->config['return']), array('sql', 'ids'))) {
            $time = microtime(true);
            $limit = (int)$this->config['limit'];
            $offset = (int)$this->config['offset'];
            // A short (or unlimited) page proves there are no more rows, but
            // only if it is not empty beyond the first page: an empty page
            // past the end would otherwise report offset as the total.
            if ($fetched !== null
                && ($limit === 0 || $fetched < $limit)
                && ($fetched > 0 || $offset === 0)
            ) {
                // String, like the COUNT path (PDO::fetchColumn), so the
                // placeholder type does not depend on the code path.
                $total = (string)($offset + (int)$fetched);
                if ($this->hasTotalVar()) {
                    $this->modx->setPlaceholder($this->config['totalVar'], $total);
                }
                $this->addTime('Total rows: <b>' . $total . '</b> (from the fetched page)', microtime(true) - $time);

                return;
            }

            // Rebuild a clone without LIMIT/OFFSET so the original query, its
            // statement and bindings remain untouched. xPDOCriteria preserves
            // the bindings when executing the derived-table count.
            $countQuery = clone $this->query;
            $countQuery->limit(0);
            $countQuery->query['sortby'] = array();
            // Cheapest exact count first: a constant projection keeps rows
            // and GROUP BY groups. When DISTINCT/HAVING/UNION need the
            // original select, normalize the derived column names instead
            // (duplicate names in a derived table are rejected by MySQL, #517).
            if (!$this->useMinimalCountProjection($countQuery)
                && !$this->normalizeCountColumns($countQuery)
            ) {
                $this->addTime('Total rows query keeps the original select: DISTINCT/HAVING/UNION cannot be reduced');
            }
            if (!$countQuery->construct()) {
                $this->setTotalFailed('Could not construct total rows query');

                return;
            }
            $q = new xPDOCriteria(
                $this->modx,
                'SELECT COUNT(*) FROM (' . $countQuery->sql . ') AS `_pdo_total`',
                $countQuery->bindings
            );
            if (!$q->stmt) {
                $this->setTotalFailed('Could not prepare total rows query');

                return;
            }

            $tstart = microtime(true);
            if (!$q->stmt->execute()) {
                $errors = $q->stmt->errorInfo();
                $this->setTotalFailed('Could not execute total rows query: ' . (isset($errors[0]) ? $errors[0] : '') . ': ' . (isset($errors[2]) ? $errors[2] : ''));

                return;
            }
            $this->modx->queryTime += microtime(true) - $tstart;
            $this->modx->executedQueries++;

            $total = $q->stmt->fetch(PDO::FETCH_COLUMN);
            if ($total === false) {
                $this->setTotalFailed('Could not fetch total rows count');

                return;
            }
            if ($this->hasTotalVar()) {
                $this->modx->setPlaceholder($this->config['totalVar'], $total);
            }

            $this->addTime('Total rows: <b>' . $total . '</b>', microtime(true) - $time);
        }
    }


    /**
     * Reports a failed total count and resets the placeholder, so a previous
     * snippet call cannot leave a stale total (#517).
     *
     * @param string $message
     */
    protected function setTotalFailed($message)
    {
        $this->addTime($message);
        if (!self::$warnedSetTotal) {
            self::$warnedSetTotal = true;
            $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] ' . $message . ' The total placeholder was reset to 0.');
        }
        if ($this->hasTotalVar()) {
            $this->modx->setPlaceholder($this->config['totalVar'], '0');
        }
    }


    /**
     * Whether a total placeholder name is configured.
     *
     * @return bool
     */
    protected function hasTotalVar()
    {
        return isset($this->config['totalVar']) && $this->config['totalVar'] !== '';
    }


    /**
     * Count a minimal projection when column normalization is not possible:
     * "SELECT 1" keeps the row count, and with GROUP BY it counts groups.
     * DISTINCT, HAVING and UNION need the original select, so they are left
     * untouched as a documented limitation.
     *
     * @param xPDOQuery $countQuery
     * @return bool
     */
    protected function useMinimalCountProjection($countQuery)
    {
        if (!empty($countQuery->query['having'])
            || !empty($countQuery->query['distinct'])
            || !empty($countQuery->query['union'])
            || empty($countQuery->query['columns'])
            || !is_array($countQuery->query['columns'])
        ) {
            return false;
        }
        foreach ($countQuery->query['columns'] as $column) {
            if (is_string($column) && preg_match('/^\s*DISTINCT\b/i', $column)) {
                return false;
            }
        }
        // xPDO escapes a bare "1" as an identifier; the alias keeps it raw.
        $countQuery->query['columns'] = array('1 AS _pdo_total');

        return true;
    }


    /**
     * Give every derived-table column a unique output name without changing the source query.
     *
     * @param xPDOQuery $countQuery
     * @return bool
     */
    protected function normalizeCountColumns($countQuery)
    {
        if (empty($this->query->stmt)
            || !method_exists($this->query->stmt, 'columnCount')
            || !method_exists($this->query->stmt, 'getColumnMeta')
            || empty($countQuery->query['columns'])
            || !is_array($countQuery->query['columns'])
        ) {
            return false;
        }

        $metadata = array();
        $columnCount = $this->query->stmt->columnCount();
        for ($i = 0; $i < $columnCount; $i++) {
            $meta = $this->query->stmt->getColumnMeta($i);
            if (!is_array($meta) || !array_key_exists('name', $meta)) {
                return false;
            }
            $metadata[] = array(
                'name' => (string)$meta['name'],
                'table' => isset($meta['table']) ? (string)$meta['table'] : '',
            );
        }
        if (empty($metadata)) {
            return false;
        }

        $entries = array();
        foreach ($countQuery->query['columns'] as $key => $expression) {
            $expression = $this->stripCountSqlComments(trim($expression));
            if ($expression === false || trim($expression) === '') {
                return false;
            }
            $entries[] = array('key' => $key, 'expression' => trim($expression));
        }
        $items = $this->resolveCountColumnItems($entries, $metadata);
        if ($items === false) {
            return false;
        }

        $reserved = array();
        foreach ($items as $item) {
            if ($item['alias'] !== null) {
                $reserved[strtolower($item['alias'])] = true;
            }
        }
        $columns = array();
        $used = array();
        $suffix = 0;
        foreach ($items as $item) {
            $alias = $item['alias'];
            if ($alias === null || isset($used[strtolower($alias)])) {
                do {
                    $alias = '_pdo_total_' . $suffix++;
                } while (isset($reserved[strtolower($alias)]) || isset($used[strtolower($alias)]));
            }
            $used[strtolower($alias)] = true;
            $expression = $item['escape']
                ? $this->quoteCountIdentifier($item['expression'])
                : $item['expression'];
            $columns[] = $expression . ' AS ' . $this->quoteCountIdentifier($alias);
        }
        $countQuery->query['columns'] = $columns;

        return true;
    }


    /**
     * Align select entries with result metadata, backtracking wildcard lengths at explicit column anchors.
     *
     * @param array $entries
     * @param array $metadata
     * @param int $index
     * @param int $offset
     * @return array|bool
     */
    protected function resolveCountColumnItems($entries, $metadata, $index = 0, $offset = 0)
    {
        if ($index >= count($entries)) {
            return $offset === count($metadata) ? array() : false;
        }
        $entry = $entries[$index];
        $remaining = count($entries) - $index - 1;
        $max = count($metadata) - $offset - $remaining;
        $wildcard = $this->getCountWildcard($entry['expression']);
        if ($wildcard !== false) {
            $items = array();
            for ($length = 0; $length < $max; $length++) {
                if (!isset($metadata[$offset + $length])) {
                    return false;
                }
                $meta = $metadata[$offset + $length];
                if ($wildcard !== '' && strcasecmp($meta['table'], $wildcard) !== 0) {
                    break;
                }
                $name = $this->quoteCountIdentifier($meta['name']);
                $expression = $meta['table'] !== ''
                    ? $this->quoteCountIdentifier($meta['table']) . '.' . $name
                    : $name;
                $items[] = array('expression' => $expression, 'alias' => null, 'escape' => false);
                $rest = $this->resolveCountColumnItems($entries, $metadata, $index + 1, $offset + $length + 1);
                if ($rest !== false) {
                    return array_merge($items, $rest);
                }
            }

            return false;
        }

        if (!isset($metadata[$offset])) {
            return false;
        }
        $meta = $metadata[$offset];
        $escape = !preg_match('/\bAS\b/i', $entry['expression'])
            && !preg_match('/\./', $entry['expression'])
            && !preg_match('/\(/', $entry['expression']);
        list($expression, $alias) = $this->splitCountColumnAlias($entry['key'], $entry['expression'], $meta['name']);
        if ($expression === '' || ($alias !== null && strcasecmp($alias, $meta['name']) !== 0)) {
            return false;
        }
        if ($alias === null && !$this->matchesCountImplicitColumn($expression, $meta)) {
            return false;
        }
        $rest = $this->resolveCountColumnItems($entries, $metadata, $index + 1, $offset + 1);
        if ($rest === false) {
            return false;
        }

        return array_merge(array(
            array('expression' => $expression, 'alias' => $alias, 'escape' => $escape),
        ), $rest);
    }


    /**
     * Anchor simple qualified and unqualified fields to their actual metadata column.
     *
     * @param string $expression
     * @param array $meta
     * @return bool
     */
    protected function matchesCountImplicitColumn($expression, $meta)
    {
        $identifier = '(?:`(?:``|[^`])+`|[a-zA-Z_][a-zA-Z0-9_$]*)';
        if (!preg_match('/^(' . $identifier . ')(?:\.(' . $identifier . '))?$/', $expression, $matches)) {
            return true;
        }
        $field = $this->unquoteCountIdentifier(isset($matches[2]) && $matches[2] !== '' ? $matches[2] : $matches[1]);
        if (strcasecmp($field, $meta['name']) !== 0) {
            return false;
        }
        if (isset($matches[2]) && $matches[2] !== '' && $meta['table'] !== '') {
            return strcasecmp($this->unquoteCountIdentifier($matches[1]), $meta['table']) === 0;
        }

        return true;
    }


    /**
     * Split a top-level explicit alias from a select expression.
     *
     * @param int|string $key
     * @param string $expression
     * @param string $metadataName
     * @return array
     */
    protected function splitCountColumnAlias($key, $expression, $metadataName)
    {
        if (!is_int($key)) {
            return array($expression, $this->unquoteCountIdentifier((string)$key));
        }

        $identifier = '(?:`(?:``|[^`])+`|\'(?:\'\'|\\\\.|[^\'\\\\])*\'|"(?:""|\\\\.|[^"\\\\])*"|[a-zA-Z_][a-zA-Z0-9_$]*)';
        if (preg_match('/\s+AS\s+(' . $identifier . ')\s*$/i', $expression, $matches, PREG_OFFSET_CAPTURE)
            && $this->isCountSqlTopLevel($expression, $matches[0][1])
        ) {
            $body = trim(substr($expression, 0, $matches[0][1]));
            if ($body !== '') {
                return array($body, $this->unquoteCountIdentifier($matches[1][0]));
            }
        }

        if (preg_match('/\s+(' . $identifier . ')\s*$/', $expression, $matches, PREG_OFFSET_CAPTURE)
            && $this->isCountSqlTopLevel($expression, $matches[0][1])
        ) {
            $alias = $this->unquoteCountIdentifier($matches[1][0]);
            $body = trim(substr($expression, 0, $matches[0][1]));
            if ($body !== '' && substr($body, -1) !== '.' && strcasecmp($metadataName, $alias) === 0) {
                return array($body, $alias);
            }
        }

        return array($expression, null);
    }


    /**
     * Remove non-executable SQL comments from a count-only select expression.
     *
     * @param string $expression
     * @return string|bool
     */
    protected function stripCountSqlComments($expression)
    {
        $result = '';
        $length = strlen($expression);
        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];
            if ($char === '`' || $char === "'" || $char === '"') {
                $quote = $char;
                $result .= $char;
                for ($i++; $i < $length; $i++) {
                    $char = $expression[$i];
                    $result .= $char;
                    if ($char === '\\' && $quote !== '`' && $i + 1 < $length) {
                        $result .= $expression[++$i];
                    } elseif ($char === $quote) {
                        if ($i + 1 < $length && $expression[$i + 1] === $quote) {
                            $result .= $expression[++$i];
                        } else {
                            break;
                        }
                    }
                }
                continue;
            }
            if ($char === '/' && $i + 1 < $length && $expression[$i + 1] === '*') {
                $executable = isset($expression[$i + 2])
                    && ($expression[$i + 2] === '!' || substr($expression, $i + 2, 2) === 'M!');
                $end = strpos($expression, '*/', $i + 2);
                if ($executable || $end === false) {
                    return false;
                }
                $result .= ' ';
                $i = $end + 1;
                continue;
            }
            $lineComment = $char === '#'
                || ($char === '-' && $i + 1 < $length && $expression[$i + 1] === '-'
                    && (!isset($expression[$i + 2]) || ctype_space($expression[$i + 2])));
            if ($lineComment) {
                while ($i < $length && $expression[$i] !== "\n" && $expression[$i] !== "\r") {
                    $i++;
                }
                $result .= ' ';
                if ($i < $length) {
                    $result .= $expression[$i];
                }
                continue;
            }
            $result .= $char;
        }

        return $result;
    }


    /**
     * Check that a position is outside parentheses and quoted strings.
     *
     * @param string $sql
     * @param int $offset
     * @return bool
     */
    protected function isCountSqlTopLevel($sql, $offset)
    {
        $depth = 0;
        $quote = null;
        for ($i = 0; $i < $offset; $i++) {
            $char = $sql[$i];
            if ($quote !== null) {
                if ($char === '\\' && $quote !== '`') {
                    $i++;
                } elseif ($char === $quote) {
                    if ($i + 1 < $offset && $sql[$i + 1] === $quote) {
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }
            if ($char === '`' || $char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
        }

        return $depth === 0 && $quote === null;
    }


    /**
     * Return an empty string for *, a table alias for alias.*, or false.
     *
     * @param string $expression
     * @return string|bool
     */
    protected function getCountWildcard($expression)
    {
        if ($expression === '*') {
            return '';
        }
        if (preg_match('/^(`(?:``|[^`])+`|[a-zA-Z_][a-zA-Z0-9_$]*)\.\*$/', $expression, $matches)) {
            return $this->unquoteCountIdentifier($matches[1]);
        }

        return false;
    }


    /**
     * @param string $identifier
     * @return string
     */
    protected function unquoteCountIdentifier($identifier)
    {
        $identifier = trim($identifier);
        $length = strlen($identifier);
        if ($length > 1) {
            $quote = $identifier[0];
            if (($quote === '`' || $quote === "'" || $quote === '"') && $identifier[$length - 1] === $quote) {
                $identifier = substr($identifier, 1, -1);
                if ($quote === '`') {
                    $identifier = str_replace('``', '`', $identifier);
                } else {
                    $identifier = str_replace($quote . $quote, $quote, $identifier);
                    $unescaped = '';
                    $length = strlen($identifier);
                    for ($i = 0; $i < $length; $i++) {
                        if ($identifier[$i] === '\\' && $i + 1 < $length) {
                            $next = $identifier[++$i];
                            $map = array('0' => "\0", 'b' => "\x08", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1a");
                            if ($next === '%' || $next === '_') {
                                $unescaped .= '\\' . $next;
                            } elseif (array_key_exists($next, $map)) {
                                $unescaped .= $map[$next];
                            } else {
                                $unescaped .= $next;
                            }
                        } else {
                            $unescaped .= $identifier[$i];
                        }
                    }
                    $identifier = $unescaped;
                }
            }
        }

        return $identifier;
    }


    /**
     * @param string $identifier
     * @return string
     */
    protected function quoteCountIdentifier($identifier)
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }


    /**
     * Add tables join to query
     */
    public function addJoins()
    {
        $time = microtime(true);
        // left join is always needed because of TVs
        if (empty($this->config['leftJoin'])) {
            $this->config['leftJoin'] = '[]';
        }

        $joinSequence = array('innerJoin', 'leftJoin', 'rightJoin');
        if (!empty($this->config['joinSequence'])) {
            if (is_string($this->config['joinSequence'])) {
                $this->config['joinSequence'] = array_map('trim', explode(',', $this->config['joinSequence']));
            }
            if (is_array($this->config['joinSequence'])) {
                $joinSequence = $this->config['joinSequence'];
            }
        }

        foreach ($joinSequence as $join) {
            if (!empty($this->config[$join])) {
                $tmp = $this->config[$join];
                if (is_string($tmp) && ($tmp[0] == '{' || $tmp[0] == '[')) {
                    $tmp = json_decode($tmp, true);
                }
                if ($join == 'leftJoin' && !empty($this->config['tvsJoin'])) {
                    $tmp = array_merge($tmp, $this->config['tvsJoin']);
                }
                foreach ($tmp as $k => $v) {
                    $class = !empty($v['class']) ? $v['class'] : $k;
                    $alias = !empty($v['alias']) ? $v['alias'] : $k;
                    $on = !empty($v['on']) ? $v['on'] : array();
                    if (!is_numeric($alias) && !is_numeric($class)) {
                        $this->query->$join($class, $alias, $on);
                        $this->addTime($join . 'ed <i>' . $class . '</i> as <b>' . $alias . '</b>',
                            microtime(true) - $time);
                        $this->aliases[$alias] = $class;
                    } else {
                        $this->addTime('Could not ' . $join . ' <i>' . $class . '</i> as <b>' . $alias . '</b>',
                            microtime(true) - $time);
                    }
                    $time = microtime(true);
                }
            }
        }
    }


    /**
     * Add select of fields
     */
    public function addSelects()
    {
        $time = microtime(true);

        if ($this->config['return'] == 'ids') {
            $this->query->select('`' . $this->config['class'] . '`.`' . $this->pk . '`');
            $this->addTime('Parameter "return" set to "ids", so we select only primary key', microtime(true) - $time);
        } elseif ($tmp = $this->config['select']) {
            if (!is_array($tmp)) {
                $tmp = (!empty($tmp) && ($tmp[0] == '{' || $tmp[0] == '['))
                    ? json_decode($tmp, true)
                    : array($this->config['class'] => $tmp);
            }
            if (!is_array($tmp)) {
                $tmp = array();
            }
            $tmp = array_merge($tmp, $this->config['tvsSelect']);
            $i = 0;
            foreach ($tmp as $class => $fields) {
                if (is_numeric($class)) {
                    $class = $alias = $this->config['class'];
                } elseif (isset($this->aliases[$class])) {
                    $alias = $class;
                    $class = $this->aliases[$alias];
                } else {
                    $alias = $class;
                }
                // Never expose sensitive modUser columns: bare ones of a
                // modUser query, qualified ones of a joined modUser (any
                // alias) and aliased expressions such as "password AS pwd".
                // The first pass also expands wildcards for modUser, because
                // the metadata expansion below cannot keep "*" in a list.
                $fields = $this->removeSensitiveUserSelectFields($fields, $class, $alias);
                if (is_string($fields) && !preg_match('/\b' . $alias . '\b|\bAS\b|\bDISTINCT\b|\(|`/i',
                        $fields) && isset($this->modx->map[$class])
                ) {
                    if ($fields == 'all' || $fields == '*' || empty($fields)) {
                        $fields = $this->modx->getSelectColumns($class, $alias);
                    } else {
                        $fields = $this->modx->getSelectColumns($class, $alias, '',
                            array_map('trim', explode(',', $fields)));
                    }
                }
                // Second pass for lists expanded from "all".
                $fields = $this->removeSensitiveUserSelectFields($fields, $class, $alias);
                // Permission checks need the class PK in every row (#515).
                $fields = $this->addPermissionPkToSelect($fields, $class, $alias);

                // A bare "DISTINCT field" list must be qualified,
                // otherwise xPDO quotes the whole string as a single
                // identifier (#311). A token followed by "(" is a function
                // call (DISTINCT COUNT(*), DISTINCT UPPER(col)), not a
                // column, and must not be qualified (#516). Trailing list
                // fields stay unqualified on purpose: they may belong to a
                // joined table, so qualifying them with the main alias could
                // produce invalid SQL; MySQL resolves them unambiguously.
                if (is_string($fields)) {
                    $fields = preg_replace_callback('/^(\\s*DISTINCT\\s+)([A-Za-z_][\\w]*|\\*)(?![\\w.])(?!\\s*\\()/i', function ($matches) use ($alias) {
                        return $matches[1] . $alias . '.' . $matches[2];
                    }, $fields, 1);
                }

                if (is_string($fields) && strpos($fields, '(') !== false) {
                    // Commas in functions stay inside one expression:
                    // split at top-level commas only (#311).
                    $fields = $this->splitSelectExpressions($fields);
                    $this->query->select($fields);
                    $this->addTime('Added selection of <b>' . $class . '</b>: <small>' . str_replace('`' . $alias . '`.',
                            '', implode(',', $fields)) . '</small>', microtime(true) - $time);
                } else {
                    $this->query->select($fields);
                    if (is_array($fields)) {
                        $fields = current($fields) . ' AS ' . current(array_flip($fields));
                    }
                    $this->addTime('Added selection of <b>' . $class . '</b>: <small>' . str_replace('`' . $alias . '`.',
                            '', $fields) . '</small>', microtime(true) - $time);
                }

                $i++;
                $time = microtime(true);
            }
        } else {
            $columns = array_keys($this->modx->getFieldMeta($this->config['class']));
            if (isset($this->config['includeContent']) && empty($this->config['includeContent']) && empty($this->config['useWeblinkUrl'])) {
                $key = array_search('content', $columns);
                if ($key !== false) {
                    unset($columns[$key]);
                }
            }
            $this->config['select'] = array($this->config['class'] => implode(',', $columns));
            $this->addSelects();
        }
    }


    /**
     * Forces the primary key into the select when &checkPermissions is used,
     * so every row can actually be permission-checked (#515).
     *
     * @param mixed $fields
     * @param string $class
     * @param string $alias
     *
     * @return mixed
     */
    protected function addPermissionPkToSelect($fields, $class, $alias)
    {
        if (empty($this->config['checkPermissions'])
            || $class !== $this->config['class']
            || (string)$this->pk === ''
        ) {
            return $fields;
        }
        $pkFields = array_filter(array_map('trim', explode(',', (string)$this->pk)));
        if (empty($pkFields)) {
            return $fields;
        }
        $isAggregate = static function ($expression) {
            return (bool)preg_match('/\b(COUNT|SUM|AVG|MIN|MAX)\s*\(/i', (string)$expression);
        };
        $escape = static function ($identifier) {
            return '`' . str_replace('`', '``', (string)$identifier) . '`';
        };
        // The PK counts as selected only when every field of a composite PK
        // is a standalone column of the main class (not a function argument,
        // not a column of a joined class, not hidden behind another alias).
        $missingPk = function ($expression) use ($pkFields, $alias) {
            $found = array();
            foreach ($this->splitSelectExpressions((string)$expression) as $part) {
                $part = trim($part);
                $outAlias = null;
                if (preg_match('/\s+AS\s+`?([A-Za-z_][\w$]*)`?\s*$/i', $part, $match)) {
                    $outAlias = strtolower($match[1]);
                    $part = trim(substr($part, 0, -strlen($match[0])));
                }
                $qualifier = '';
                if (preg_match('/^([A-Za-z_][\w$]*)\s*\.\s*/', $part, $match)) {
                    $qualifier = strtolower($match[1]);
                    $part = substr($part, strlen($match[0]));
                }
                if ($qualifier !== '' && $qualifier !== strtolower($alias)) {
                    continue;
                }
                $column = strtolower(trim(str_replace('`', '', $part)));
                if ($outAlias !== null && $outAlias !== $column) {
                    continue;
                }
                $found[$column] = true;
            }
            $missing = array();
            foreach ($pkFields as $pkField) {
                if (!isset($found[strtolower($pkField)])) {
                    $missing[] = $pkField;
                }
            }

            return $missing;
        };

        if (is_array($fields)) {
            $flat = array();
            $collect = function ($value) use (&$collect, &$flat) {
                if (is_array($value)) {
                    foreach ($value as $item) {
                        $collect($item);
                    }
                } elseif (is_string($value)) {
                    $flat[] = $value;
                }
            };
            foreach ($fields as $expression) {
                $collect($expression);
            }
            foreach ($flat as $expression) {
                if ($isAggregate($expression)
                    || preg_match('/^\s*(?:`?[A-Za-z_][\w$]*`?\s*\.\s*)?\*\s*$/', $expression)
                ) {
                    return $fields;
                }
            }
            foreach ($missingPk(implode(',', $flat)) as $pkField) {
                $fields[] = $escape($alias) . '.' . $escape($pkField);
            }

            return $fields;
        }
        if (!is_string($fields)) {
            return $fields;
        }
        $trimmed = strtolower(trim($fields));
        if ($trimmed === '' || $trimmed === '*'
            || $trimmed === 'all'
            || $trimmed === strtolower($alias) . '.*'
            || $trimmed === '`' . strtolower($alias) . '`.*'
            || $isAggregate($fields)
        ) {
            return $fields;
        }
        $missing = $missingPk($fields);
        foreach ($missing as $pkField) {
            $fields .= ',' . $escape($alias) . '.' . $escape($pkField);
        }

        return $fields;
    }


    /**
     * Removes select expressions that expose sensitive modUser columns.
     *
     * Covers bare columns of a modUser query, qualified columns of a joined
     * modUser under any alias, and aliased expressions such as
     * "password AS pwd" or "modUser.password AS secret". Row-level cleanup
     * in cleanSensitiveUserFields() stays as the second line of defense.
     *
     * @param mixed $fields Select expression or field list
     * @param string $class Class the fields belong to
     * @param string $alias Alias of that class in the query
     * @param bool $fallback Keep the PK when everything was removed
     *
     * @return mixed
     */
    protected function removeSensitiveUserSelectFields($fields, $class, $alias, $fallback = true)
    {
        if (!$this->modx->getOption('pdotools_remove_user_sensitive_data', null, true)) {
            return $fields;
        }
        // xPDO select arrays are "alias => column expression", so only the
        // values are sanitized; an entry whose column is removed is dropped.
        if (is_array($fields)) {
            $clean = array();
            foreach ($fields as $key => $value) {
                if (is_array($value)) {
                    $value = $this->removeSensitiveUserSelectFields($value, $class, $alias, false);
                    if (!empty($value)) {
                        $clean[$key] = $value;
                    }
                    continue;
                }
                if (!is_string($value)) {
                    $clean[$key] = $value;
                    continue;
                }
                $value = $this->removeSensitiveUserSelectFields($value, $class, $alias, false);
                if ($value !== '') {
                    $clean[$key] = $value;
                }
            }
            if (empty($clean) && $fallback) {
                $clean[] = $this->getUserSelectFallback($class, $alias);
            }

            return $clean;
        }
        if (!is_string($fields) || $fields === '') {
            return $fields;
        }

        $qualifiers = array();
        foreach ((array)$this->aliases as $aliasName => $className) {
            if (is_string($aliasName) && is_string($className)) {
                $qualifiers[strtolower($aliasName)] = $className;
            }
        }
        $qualifiers[strtolower($alias)] = $class;
        $qualifiers[strtolower($class)] = $class;

        if ($this->modUserTableName === null) {
            $this->modUserTableName = strtolower(str_replace('`', '', (string)$this->modx->getTableName('modUser')));
        }
        $userSource = is_a($class, 'modUser', true);
        foreach ($qualifiers as $qualifierClass) {
            if (is_a($qualifierClass, 'modUser', true)) {
                $userSource = true;
                break;
            }
        }
        if (!$userSource
            && stripos($fields, 'moduser') === false
            && ($this->modUserTableName === '' || stripos($fields, $this->modUserTableName) === false)
        ) {
            return $fields;
        }

        $kept = array();
        $removed = array();
        $hasComment = false;
        foreach ($this->splitSelectExpressions($fields) as $expression) {
            if ($expression === '') {
                continue;
            }
            if (strpos($expression, '/*') !== false || strpos($expression, '--') !== false || strpos($expression, '#') !== false) {
                // SQL comments carry no column semantics and xPDO escapes
                // anything it cannot parse; drop them from the select list.
                $expression = preg_replace('/\/\*(?!!).*?\*\//s', ' ', $expression);
                $expression = preg_replace('/(^|\s)--(?=\s|$)[^\n]*/m', '$1 ', $expression);
                $expression = preg_replace('/#[^\n]*/', ' ', $expression);
                $expression = trim(preg_replace('/\s+/', ' ', (string)$expression));
                if ($expression === '') {
                    continue;
                }
            }
            // Wildcards of modUser sources are expanded without sensitive
            // columns; xPDO's own "alias.*" expansion also prefixes keys.
            if (preg_match('/^\s*(DISTINCT\s+)?(?:`?([A-Za-z_][\w$]*)`?\s*\.\s*)?\*\s*$/i', $expression, $wildcard)) {
                $distinct = !empty($wildcard[1]) ? 'DISTINCT ' : '';
                $qualifier = !empty($wildcard[2]) ? strtolower($wildcard[2]) : '';
                $wildcardClass = $qualifier !== ''
                    ? (isset($qualifiers[$qualifier]) ? $qualifiers[$qualifier] : null)
                    : $class;
                $wildcardAlias = $qualifier !== '' ? $wildcard[2] : $alias;
                if ($wildcardClass !== null
                    && is_a($wildcardClass, 'modUser', true)
                    && isset($this->modx->map[$wildcardClass])
                ) {
                    $columns = array_diff(
                        array_keys($this->modx->getFieldMeta($wildcardClass)),
                        self::SENSITIVE_USER_FIELDS
                    );
                    $expanded = $this->modx->getSelectColumns($wildcardClass, $wildcardAlias, '', $columns);
                    if ($expanded !== '') {
                        $kept[] = $distinct . $expanded;
                        continue;
                    }
                }
                $kept[] = $expression;
                continue;
            }
            if ($this->selectExposesSensitiveUserField($expression, $class, $qualifiers)) {
                $removed[] = $expression;
            } else {
                $kept[] = $expression;
            }
        }

        if (!empty($removed)) {
            // Only the number is logged: expressions are user input and may
            // contain newlines, markup or literals that must not reach logs.
            $this->addTime('Removed <b>' . count($removed) . '</b> sensitive modUser column expression(s) from the select');
            if (!self::$warnedSensitiveUserSelect) {
                self::$warnedSensitiveUserSelect = true;
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] ' . count($removed) . ' sensitive modUser column expression(s) were removed from the select. Set the pdotools_remove_user_sensitive_data system setting to 0 to disable this protection.');
            }
        }

        if (empty($kept)) {
            return $fallback ? $this->getUserSelectFallback($class, $alias) : '';
        }

        return implode(',', $kept);
    }


    /**
     * Fallback select when every requested expression was sensitive: the PK
     * of the class, or a wildcard (expanded on the next pass for modUser).
     *
     * @param string $class
     * @param string $alias
     *
     * @return string
     */
    protected function getUserSelectFallback($class, $alias)
    {
        $escape = static function ($identifier) {
            return '`' . str_replace('`', '``', (string)$identifier) . '`';
        };
        if (!isset($this->modx->map[$class])) {
            return $escape($alias) . '.*';
        }
        $pk = $this->modx->getPK($class);
        $pk = array_filter(array_map('trim', is_array($pk) ? $pk : array((string)$pk)));
        if (empty($pk)) {
            return $escape($alias) . '.*';
        }
        $fields = array();
        foreach ($pk as $pkField) {
            $fields[] = $escape($alias) . '.' . $escape($pkField);
        }

        return implode(',', $fields);
    }


    /**
     * Splits a select expression by top-level commas, respecting quotes
     * (including doubled and backslash-escaped ones), backticks and
     * parentheses.
     *
     * @param string $fields
     *
     * @return array
     */
    protected function splitSelectExpressions($fields)
    {
        $parts = array();
        $current = '';
        $depth = 0;
        $quote = null;
        $length = strlen($fields);
        for ($i = 0; $i < $length; $i++) {
            $ch = $fields[$i];
            if ($quote !== null) {
                if ($ch === $quote) {
                    if ($i + 1 < $length && $fields[$i + 1] === $quote) {
                        $current .= $ch . $ch;
                        $i++;
                        continue;
                    }
                    $quote = null;
                } elseif ($ch === '\\' && $quote !== '`' && $i + 1 < $length) {
                    $current .= $ch . $fields[++$i];
                    continue;
                }
                $current .= $ch;
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $current .= $ch;
                continue;
            }
            // SQL comments are opaque: a comma inside them is not a delimiter.
            if ($ch === '/' && $i + 1 < $length && $fields[$i + 1] === '*') {
                $end = strpos($fields, '*/', $i + 2);
                $end = $end === false ? $length : $end + 2;
                $current .= substr($fields, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($ch === '-' && $i + 1 < $length && $fields[$i + 1] === '-'
                && ($i + 2 >= $length || ctype_space($fields[$i + 2]))
            ) {
                $end = strpos($fields, "\n", $i + 2);
                $end = $end === false ? $length : $end;
                $current .= substr($fields, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($ch === '#') {
                $end = strpos($fields, "\n", $i + 1);
                $end = $end === false ? $length : $end;
                $current .= substr($fields, $i, $end - $i);
                $i = $end - 1;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth = max(0, $depth - 1);
            } elseif ($ch === ',' && $depth === 0) {
                $parts[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $ch;
        }
        $parts[] = trim($current);

        return $parts;
    }


    /**
     * Whether a select expression reads a sensitive modUser column.
     *
     * @param string $expression
     * @param string $class Class the select entry belongs to
     * @param array $qualifiers Lowercase alias/class name => class name
     *
     * @return bool
     */
    protected function selectExposesSensitiveUserField($expression, $class, array $qualifiers)
    {
        $isUserClass = is_a($class, 'modUser', true);
        // String literals are data, not columns.
        $source = preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", "''", (string)$expression);
        $source = str_replace('`', '', (string)$source);
        // SQL comments are not part of the expression.
        $source = preg_replace('/\/\*(?!!).*?\*\//s', ' ', (string)$source);
        $source = preg_replace('/(^|\s)--(?=\s|$)[^\n]*/m', '$1 ', (string)$source);
        $source = preg_replace('/#[^\n]*/', ' ', (string)$source);
        // Output aliases are not column references: "id AS password" is safe.
        $source = preg_replace('/\bAS\s+[A-Za-z_][\w$]*/i', ' AS ', $source);
        if (!preg_match_all('/(?:([A-Za-z_][\w$]*)\s*\.\s*)?([A-Za-z_][\w$]*)/', $source, $matches, PREG_SET_ORDER)) {
            return false;
        }

        if ($this->modUserTableName === null) {
            $this->modUserTableName = strtolower(str_replace('`', '', (string)$this->modx->getTableName('modUser')));
        }
        $userTable = $this->modUserTableName;
        $userNames = array('moduser' => true);
        foreach ($qualifiers as $qualifierName => $qualifierClass) {
            if (is_a($qualifierClass, 'modUser', true)) {
                $userNames[$qualifierName] = true;
            }
        }
        // A bare sensitive column is suspicious when the expression itself
        // touches modUser, e.g. a subquery "(SELECT password FROM modUser)".
        $referencesUser = false;
        foreach ($matches as $match) {
            if (!empty($match[1])) {
                $qualifier = strtolower($match[1]);
                if ((isset($qualifiers[$qualifier]) && is_a($qualifiers[$qualifier], 'modUser', true))
                    || ($userTable !== '' && strtolower($match[2]) === $userTable)
                ) {
                    $referencesUser = true;
                }
            } else {
                $name = strtolower($match[2]);
                if (isset($userNames[$name]) || ($userTable !== '' && $name === $userTable)) {
                    $referencesUser = true;
                }
            }
        }

        $sensitive = array_flip(self::SENSITIVE_USER_FIELDS);
        $hasJoinedUser = false;
        foreach ($qualifiers as $qualifierClass) {
            if (is_a($qualifierClass, 'modUser', true)) {
                $hasJoinedUser = true;
                break;
            }
        }
        foreach ($matches as $match) {
            $name = strtolower($match[2]);
            if (!isset($sensitive[$name])) {
                continue;
            }
            if (!empty($match[1])) {
                $qualifier = strtolower($match[1]);
                if (isset($qualifiers[$qualifier]) && is_a($qualifiers[$qualifier], 'modUser', true)) {
                    return true;
                }
                // Unknown qualifier (e.g. a subquery-local alias "u"): the
                // column is suspicious when the expression touches modUser.
                if ($referencesUser) {
                    return true;
                }
                // Qualified column of another table: not a modUser leak.
                continue;
            }
            // A bare column of a query that selects or joins modUser may
            // resolve to it, so it cannot be trusted either.
            if ($isUserClass || $hasJoinedUser || $referencesUser) {
                return true;
            }
        }

        return false;
    }


    /**
     * Runs sensitive-field cleanup when the main class or any joined class
     * is a modUser.
     *
     * @param array $rows
     *
     * @return array
     */
    protected function cleanJoinedUserFields($rows)
    {
        $joinedUser = false;
        $userAliases = array('moduser');
        foreach ((array)$this->aliases as $aliasName => $className) {
            if (is_string($className) && is_a($className, 'modUser', true)) {
                $joinedUser = true;
                if (is_string($aliasName)) {
                    $userAliases[] = strtolower($aliasName);
                }
            }
        }
        if (is_a($this->config['class'], 'modUser', true)) {
            $userAliases[] = strtolower($this->config['class']);
        }

        if ($joinedUser || is_a($this->config['class'], 'modUser', true)) {
            return $this->cleanJoinedSensitiveUserFields($rows, array_values(array_unique($userAliases)));
        }

        return $this->cleanSensitiveUserFields($rows);
    }


    /**
     * Group query by given field
     */
    public function addGrouping()
    {
        if (!empty($this->config['groupby'])) {
            $time = microtime(true);
            $groupby = $this->config['groupby'];
            $this->query->groupby($groupby);
            $this->addTime('Grouped by <b>' . $groupby . '</b>', microtime(true) - $time);
        }
    }


    /**
     * Add sort to query
     */
    public function addSort()
    {
        $time = microtime(true);
        $tmp = $this->config['sortby'];
        if (empty($tmp) || (is_string($tmp) && in_array(strtolower($tmp), array('resources', 'ids')))) {
            $resources = $this->config['class'] . '.' . $this->pk . ':IN';
            if (!empty($this->config['where'][$resources])) {
                $tmp = array(
                    'FIELD(`' . $this->config['class'] . '`.`' . $this->pk . '`,\'' . implode('\',\'',
                        $this->config['where'][$resources]) . '\')' => '',
                );
            } else {
                $tmp = array(
                    $this->config['class'] . '.' . $this->pk => !empty($this->config['sortdir'])
                        ? $this->config['sortdir']
                        : 'ASC',
                );
            }
        } elseif (is_string($tmp)) {
            if ($tmp !== '' && ($tmp[0] == '{' || $tmp[0] == '[')) {
                $decodedSorts = json_decode($tmp, true);
                // Invalid JSON falls back to the plain field interpretation
                // instead of leaving $tmp null for the code below.
                if (!is_array($decodedSorts) && json_last_error() !== JSON_ERROR_NONE) {
                    if (!self::$warnedSortbyJson) {
                        self::$warnedSortbyJson = true;
                        $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] &sortby is not valid JSON and was used as a plain field name.');
                    }
                }
                $tmp = is_array($decodedSorts) ? $decodedSorts : array($tmp => $this->config['sortdir']);
            } else {
                $tmp = array($tmp => $this->config['sortdir']);
            }
        }
        // Normalize list forms to a field => direction map: a plain list
        // of field names, a list of {property, direction} objects, and
        // single-pair objects all mean the same thing (#429).
        if (is_array($tmp)) {
            $sortdirs = isset($this->config['sortdir']) ? $this->config['sortdir'] : 'ASC';
            if (is_string($sortdirs) && strpos(trim($sortdirs), '[') === 0) {
                $decodedDirs = json_decode($sortdirs, true);
                if (is_array($decodedDirs)) {
                    $sortdirs = $decodedDirs;
                }
            }
            $normalizedSorts = array();
            $sortIndex = 0;
            // Splits a trailing embedded ASC/DESC off a field name.
            $extractEmbedded = function ($field) {
                if (is_string($field) && preg_match('/\s+(ASC|DESC)\s*$/i', $field, $embeddedMatch, PREG_OFFSET_CAPTURE)) {
                    return array(
                        trim(substr($field, 0, $embeddedMatch[0][1])),
                        strtoupper($embeddedMatch[1][0]),
                    );
                }

                return array($field, null);
            };
            $pickDirection = function ($explicit, $index) use ($sortdirs) {
                if (is_string($explicit) && strpos(trim($explicit), '[') === 0) {
                    $decodedExplicit = json_decode($explicit, true);
                    $explicit = is_array($decodedExplicit) && isset($decodedExplicit[$index])
                        ? $decodedExplicit[$index]
                        : null;
                }
                if (is_scalar($explicit) && (string)$explicit !== '') {
                    return (string)$explicit;
                }
                if (is_array($sortdirs) && isset($sortdirs[$index]) && is_scalar($sortdirs[$index])) {
                    return (string)$sortdirs[$index];
                }

                return is_scalar($sortdirs) && (string)$sortdirs !== '' ? (string)$sortdirs : 'ASC';
            };
            foreach ($tmp as $sortKey => $sortValue) {
                // A trailing ASC/DESC in the sortby string itself is an
                // embedded direction: honour it instead of appending a
                // second, defaulted one ("col desc ASC" is invalid SQL,
                // #311/#429 regression).
                $embeddedDirection = null;
                if (is_string($sortKey)) {
                    list($sortKey, $embeddedDirection) = $extractEmbedded($sortKey);
                }
                $hasExplicitDirection = false;
                if (is_scalar($sortValue) && (string)$sortValue !== '') {
                    $hasExplicitDirection = true;
                    if (is_string($sortValue) && strpos(trim($sortValue), '[') === 0) {
                        $decodedValue = json_decode($sortValue, true);
                        $hasExplicitDirection = is_array($decodedValue) && isset($decodedValue[$sortIndex])
                            && is_scalar($decodedValue[$sortIndex]) && (string)$decodedValue[$sortIndex] !== '';
                    }
                }
                if (!$hasExplicitDirection) {
                    $hasExplicitDirection = (is_array($sortdirs) && isset($sortdirs[$sortIndex]) && is_scalar($sortdirs[$sortIndex]) && (string)$sortdirs[$sortIndex] !== '')
                        || (is_scalar($sortdirs) && trim((string)$sortdirs) !== '');
                }
                if (is_int($sortKey)) {
                    if (is_array($sortValue)) {
                        $field = null;
                        $direction = null;
                        if (array_key_exists('property', $sortValue)) {
                            $field = $sortValue['property'];
                            $direction = isset($sortValue['direction']) ? $sortValue['direction'] : null;
                        } elseif (array_key_exists('field', $sortValue) || array_key_exists('direction', $sortValue)) {
                            // The undocumented {field, direction} alias form:
                            // reject this entry instead of turning its keys
                            // into garbage sort fields (#528).
                            if (!self::$warnedSortbyAlias) {
                                self::$warnedSortbyAlias = true;
                                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] &sortby entry with "field"/"direction" keys is not supported and was skipped. Use "property"/"direction".');
                            }
                            $sortIndex++;
                            continue;
                        } else {
                            foreach ($sortValue as $pairField => $pairDirection) {
                                list($pairField, $embeddedDirection) = $extractEmbedded((string)$pairField);
                                $resolvedDirection = $pickDirection($pairDirection, $sortIndex);
                                if ($embeddedDirection !== null && !$hasExplicitDirection) {
                                    $resolvedDirection = $embeddedDirection;
                                }
                                $normalizedSorts[$pairField] = $resolvedDirection;
                            }
                        }
                        if ($field !== null && is_scalar($field)) {
                            list($field, $embeddedDirection) = $extractEmbedded((string)$field);
                            $resolvedDirection = $pickDirection($direction, $sortIndex);
                            if ($embeddedDirection !== null && !$hasExplicitDirection) {
                                $resolvedDirection = $embeddedDirection;
                            }
                            $normalizedSorts[$field] = $resolvedDirection;
                        }
                    } elseif (is_scalar($sortValue) && (string)$sortValue !== '' && !is_numeric($sortValue)) {
                        list($field, $embeddedDirection) = $extractEmbedded((string)$sortValue);
                        $resolvedDirection = $pickDirection(null, $sortIndex);
                        if ($embeddedDirection !== null && !$hasExplicitDirection) {
                            $resolvedDirection = $embeddedDirection;
                        }
                        $normalizedSorts[$field] = $resolvedDirection;
                    }
                } else {
                    $direction = $pickDirection($sortValue, $sortIndex);
                    if ($embeddedDirection !== null && !$hasExplicitDirection) {
                        $direction = $embeddedDirection;
                    }
                    $normalizedSorts[$sortKey] = $direction;
                }
                $sortIndex++;
            }
            $tmp = $normalizedSorts;
        }

        if (!empty($this->config['sortbyTV']) && !array_key_exists($this->config['sortbyTV'], $tmp)) {
            $tvDirection = !empty($this->config['sortdirTV'])
                ? $this->config['sortdirTV']
                : (!empty($this->config['sortdir'])
                    ? $this->config['sortdir']
                    : 'ASC'
                );
            if (is_string($tvDirection) && strpos(trim($tvDirection), '[') === 0) {
                $decodedTvDirection = json_decode($tvDirection, true);
                $tvDirection = is_array($decodedTvDirection) && isset($decodedTvDirection[0])
                    ? $decodedTvDirection[0]
                    : 'ASC';
            } elseif (is_array($tvDirection)) {
                $tvDirection = isset($tvDirection[0]) ? $tvDirection[0] : 'ASC';
            }
            $tmp2[$this->config['sortbyTV']] = is_scalar($tvDirection) ? (string)$tvDirection : 'ASC';
            $tmp = array_merge($tmp2, $tmp);
            if (!empty($this->config['sortbyTVType'])) {
                $tv = strtolower($this->config['sortbyTV']);
                if (array_key_exists($tv, $this->config['tvsJoin'])) {
                    if (!empty($this->config['tvsJoin'][$tv]['tv'])) {
                        $this->config['tvsJoin'][$tv]['tv']['type'] = $this->config['sortbyTVType'];
                    }
                }
            }
        }

        $fields = $this->modx->getFields($this->config['class']);
        $fieldsLower = array_change_key_case($fields, CASE_LOWER);
        $sorts = $this->replaceTVCondition($tmp);
        foreach ($sorts as $sortby => $sortdir) {
            if (preg_match_all('#`TV(.*?)`#', $sortby, $matches)) {
                foreach ($matches[1] as $tv) {
                    if (array_key_exists($tv, $this->config['tvsJoin'])) {
                        $tv = preg_quote($tv, '#');
                        $params = $this->config['tvsJoin'][$tv]['tv'];
                        switch ($params['type']) {
                            case 'number':
                            case 'decimal':
                                $sortby = preg_replace('#(TV' . $tv . '\.value|`TV' . $tv . '`\.`value`)#',
                                    'CAST($1 AS DECIMAL(13,3))', $sortby);
                                break;
                            case 'int':
                            case 'integer':
                                $sortby = preg_replace('#(TV' . $tv . '\.value|`TV' . $tv . '`\.`value`)#',
                                    'CAST($1 AS SIGNED INTEGER)', $sortby);
                                break;
                            case 'date':
                            case 'datetime':
                                $sortby = preg_replace('#(TV' . $tv . '\.value|`TV' . $tv . '`\.`value`)#',
                                    'CAST($1 AS DATETIME)', $sortby);
                                break;
                        }
                    }
                }
            } elseif (array_key_exists($sortby, $fields)) {
                $sortby = $this->config['class'] . '.' . $sortby;
            } else {
                // A simple sort field of the main class that does not exist
                // (e.g. the default `publishedon` sortby on a non-resource
                // class) would only break the query with an SQL error.
                // Fall back to the primary key instead. Left untouched:
                // fields of other classes, unqualified fields when joins
                // are present (may belong to a join) and unqualified select
                // aliases (may be computed columns of a custom &select).
                if (trim((string)$this->pk) !== '') {
                    $hasJoins = !empty($this->query->query['from']['joins']);
                    $aliasesLower = array();
                    $selectSources = array(
                        isset($this->config['select']) ? $this->config['select'] : null,
                        isset($this->query->query['columns']) ? $this->query->query['columns'] : null,
                    );
                    while (!empty($selectSources)) {
                        $selectSource = array_pop($selectSources);
                        if (is_array($selectSource)) {
                            foreach ($selectSource as $selectKey => $selectValue) {
                                if (is_string($selectKey) && preg_match('/^[A-Za-z_][\w]*$/', $selectKey)) {
                                    $aliasesLower[strtolower($selectKey)] = true;
                                }
                                $selectSources[] = $selectValue;
                            }
                        } elseif (is_string($selectSource)
                            && preg_match_all('/\bAS\s+`?([A-Za-z_][\w]*)`?/i', $selectSource, $aliasMatches)
                        ) {
                            foreach ($aliasMatches[1] as $alias) {
                                $aliasesLower[strtolower($alias)] = true;
                            }
                        }
                    }
                    $fallbackSortby = '';
                    foreach (explode(',', $this->pk) as $pkField) {
                        $fallbackSortby .= ($fallbackSortby !== '' ? ',' : '') . $this->config['class'] . '.' . trim($pkField);
                    }
                    $parts = explode(',', $sortby);
                    foreach ($parts as &$part) {
                        $candidate = trim(str_replace('`', '', $part));
                        $fieldClass = null;
                        $fieldName = null;
                        if (preg_match('/^([A-Za-z_][\w]*)\.([A-Za-z_][\w]*)(?:\s+(?:ASC|DESC))?$/i', $candidate, $matches)) {
                            $fieldClass = $matches[1];
                            $fieldName = $matches[2];
                        } elseif (preg_match('/^([A-Za-z_][\w]*)(?:\s+(?:ASC|DESC))?$/i', $candidate, $matches)) {
                            $fieldName = $matches[1];
                        }
                        if ($fieldName !== null && !array_key_exists(strtolower($fieldName), $fieldsLower)) {
                            $isMainClassField = $fieldClass === null
                                ? !$hasJoins && !isset($aliasesLower[strtolower($fieldName)])
                                : strtolower($fieldClass) === strtolower($this->config['class']);
                            if ($isMainClassField) {
                                $this->addTime('Sort field <b>' . $part . '</b> not found in class <b>' . $this->config['class'] . '</b>, sorted by <b>' . $this->pk . '</b> instead');
                                if (!self::$warnedSortFallback) {
                                    self::$warnedSortFallback = true;
                                    $this->modx->log(modX::LOG_LEVEL_WARN, '[pdoTools] Sort field "' . $part . '" was not found in class "' . $this->config['class'] . '" and was replaced by the primary key. Check the &sortby value.');
                                }
                                $part = $fallbackSortby;
                            }
                        }
                    }
                    unset($part);
                    $sortby = implode(',', $parts);
                }
            }
            // Escaping of columns names
            $tmp = explode(',', $sortby);
            array_walk($tmp, function (&$value) {
                if (strpos($value, '`') === false) {
                    $value = preg_replace('#(.*?)\.(.*?)\s#', '`$1`.`$2`', $value);
                }
            });
            $sortby = implode(',', $tmp);
            if (!is_string($sortdir) || !in_array(strtoupper($sortdir), array('ASC', 'DESC', ''), true)) {
                $sortdir = 'ASC';
            }

            // Use reflection to check clause by protected method of xPDOQuery
            $isValidClause = new ReflectionMethod('xPDOQuery', 'isValidClause');
            $isValidClause->setAccessible(true);
            $isValidClause->invoke($this->query, $sortby);
            if (!$isValidClause->invoke($this->query, $sortby)) {
                $message = 'SQL injection attempt detected in sortby column; clause rejected';
                $this->modx->log(xPDO::LOG_LEVEL_ERROR, $message);
                $this->addTime($message . ': ' . $sortby);
            } elseif (!empty($sortby)) {
                $this->query->query['sortby'][] = array(
                    'column' => $sortby,
                    'direction' => $sortdir
                );
                $this->addTime('Sorted by <b>' . $sortby . '</b>, <b>' . $sortdir . '</b>', microtime(true) - $time);
            }
        }
    }


    /**
     * Set parameters and prepare query
     *
     * @return PDOStatement
     */
    public function prepareQuery()
    {
        if ($limit = (int)$this->config['limit']) {
            $offset = (int)$this->config['offset'];
            $time = microtime(true);
            $this->query->limit($limit, $offset);
            $this->addTime('Limited to <b>' . $limit . '</b>, offset <b>' . $offset . '</b>', microtime(true) - $time);
        }

        return $this->query->prepare();
    }


    /**
     * Add selection of template variables to query
     */
    public function addTVs()
    {
        $time = microtime(true);

        $includeTVs = $this->config['includeTVs'];
        $tvPrefix = !empty($this->config['tvPrefix']) ?
            trim($this->config['tvPrefix'])
            : '';

        if (!empty($this->config['includeTVList'])) {
            if (empty($includeTVs) || is_numeric($includeTVs)) {
                $this->config['includeTVs'] = $includeTVs = $this->config['includeTVList'];
            } elseif (is_string($includeTVs)) {
                // Both lists given: union them instead of silently
                // dropping the alias values.
                $merged = array_unique(array_merge(
                    array_map('trim', explode(',', $includeTVs)),
                    array_map('trim', explode(',', (string)$this->config['includeTVList']))
                ));
                $this->config['includeTVs'] = $includeTVs = implode(',', $merged);
            }
        }
        // Named prepareTVs/processTVs imply those TVs must be joined,
        // like sortbyTV below (#449). "=1" means "all included TVs" per
        // the lexicon, so with nothing included it cannot prepare
        // anything: warn once instead of silently doing nothing.
        $namedPrepareTvs = array();
        $wantsAllPrepareTvs = false;
        foreach (array('prepareTVs', 'processTVs') as $prepareParam) {
            $prepareRaw = isset($this->config[$prepareParam]) ? $this->config[$prepareParam] : '';
            if (is_array($prepareRaw)) {
                $prepareRaw = implode(',', array_map('strval', $prepareRaw));
                $this->config[$prepareParam] = $prepareRaw;
            }
            $prepareValue = is_scalar($prepareRaw) ? trim((string)$prepareRaw) : '';
            if (is_numeric($prepareValue) && $prepareValue == 1 && strpos($prepareValue, ',') === false) {
                $wantsAllPrepareTvs = true;
            } elseif ($prepareValue !== '') {
                $namedPrepareTvs = array_merge($namedPrepareTvs,
                    array_values(array_filter(array_map('trim', explode(',', $prepareValue)))));
            }
        }
        if (!empty($namedPrepareTvs)) {
            $currentTvs = empty($includeTVs) || is_numeric($includeTVs)
                ? array()
                : array_map('trim', explode(',', (string)$includeTVs));
            $mergedTvs = array_filter(array_unique(array_merge($currentTvs, $namedPrepareTvs)), function ($tv) {
                return $tv !== '';
            });
            $includeTVs = implode(',', array_values($mergedTvs));
            $this->config['includeTVs'] = $includeTVs;
        }
        if ($wantsAllPrepareTvs && empty($includeTVs)) {
            $this->addTime('prepareTVs/processTVs=1 requested without includeTVs: nothing prepared');
            if (!self::$warnedPrepareTvAll) {
                self::$warnedPrepareTvAll = true;
                // ERROR on purpose (#513): snippet defaults for
                // prepareTVs are now '' (see _build/properties), and
                // prepareRows() treats '' as "prepare all included
                // TVs", so default calls keep the old behaviour
                // silently. A '1' reaching this point was set
                // explicitly (user property or programmatic config;
                // stored DB properties are rewritten on upgrade) and
                // must stay visible at the default log_level=1, same
                // convention as the pdotools.class.php warnings.
                $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] prepareTVs/processTVs=1 without includeTVs: no TVs are prepared. Specify includeTVs to prepare TVs.');
            }
        }

        if (!empty($this->config['sortbyTV'])) {
            $includeTVs .= empty($includeTVs)
                ? $this->config['sortbyTV']
                : ',' . $this->config['sortbyTV'];
        }

        if (!empty($includeTVs)) {
            $class = !empty($this->config['joinTVsTo'])
                ? $this->config['joinTVsTo']
                : $this->config['class'];
            $subclass = preg_grep('#^' . $class . '#i', $this->modx->classMap['modResource']);
            if (!preg_match('#^modResource$#i', $class) && !count($subclass)) {
                $this->modx->log(modX::LOG_LEVEL_ERROR,
                    '[pdoTools] Could not join TVs to the class "' . $class . '" that is not a subclass of the "modResource". Try to specify correct class in the "joinTVsTo" parameter.');
            } else {
                $tvs = array_map('trim', explode(',', $includeTVs));
                $tvs = array_unique($tvs);
                if (!empty($tvs)) {
                    $q = $this->modx->newQuery('modTemplateVar', array('name:IN' => $tvs));
                    $q->select('id,name,type,default_text');
                    $tstart = microtime(true);
                    if ($q->prepare() && $q->stmt->execute()) {
                        $this->modx->queryTime += microtime(true) - $tstart;
                        $this->modx->executedQueries++;
                        $tvs = array();
                        while ($tv = $q->stmt->fetch(PDO::FETCH_ASSOC)) {
                            $name = strtolower($tv['name']);
                            $alias = 'TV' . $name;
                            $this->config['tvsJoin'][$name] = array(
                                'class' => 'modTemplateVarResource',
                                'alias' => $alias,
                                'on' => '`TV' . $name . '`.`contentid` = `' . $class . '`.`id` AND `TV' . $name . '`.`tmplvarid` = ' . $tv['id'],
                                'tv' => $tv,
                            );
                            $this->config['tvsSelect'][$alias] = array('`' . $tvPrefix . $tv['name'] . '`' => 'IFNULL(`' . $alias . '`.`value`, ' . $this->modx->quote($tv['default_text']) . ')');
                            $tvs[] = $tv['name'];
                        }

                        $this->addTime('Included list of tvs: <b>' . implode(', ', $tvs) . '</b>',
                            microtime(true) - $time);
                    }
                }
            }
        }
    }


    /**
     * Whether category membership can be delegated to core EXISTS predicates.
     *
     * @param array $where Current conditions
     * @return bool
     */
    public function supportsCategoryMemberExists($where = array())
    {
        $class = !empty($this->config['class']) ? $this->config['class'] : 'modResource';
        if (!is_a($class, 'msProduct', true)
            || empty($this->modx->classMap['modResource'])
            || !in_array('msCategory', $this->modx->classMap['modResource'])
            || !empty($this->config['disableMS2'])
            || !empty($this->config['disableConditions'])
        ) {
            return false;
        }

        return !$this->hasCategoryMemberParentCondition($where);
    }


    /**
     * Existing parent conditions disable core parents processing in additionalConditions().
     *
     * @param array $where
     * @return bool
     */
    protected function hasCategoryMemberParentCondition($where)
    {
        // Mirror the parent detection in additionalConditions() exactly
        // (same key shapes, one nesting level, same raw-string rule), so
        // the capability answer matches what the core will actually do.
        $class = !empty($this->config['class']) ? $this->config['class'] : 'modResource';
        foreach ((array)$where as $key => $value) {
            if (!is_numeric($key) && strpos($key, 'parent') === 0 || strpos($key, $class . '.parent') !== false) {
                return true;
            } elseif (is_numeric($key) && is_array($value)) {
                foreach ($value as $key2 => $value2) {
                    if (strpos($key2, 'parent') === 0 || strpos($key2, $class . '.parent') !== false) {
                        return true;
                    }
                }
            } elseif (is_numeric($key) && is_string($value) && strpos($value, $class) !== false && preg_match('/\bparent\b/i', $value)) {
                return true;
            }
        }

        return false;
    }


    /**
     * This method handles popular parameters and adds conditions to query
     *
     * @param array $where Current conditions
     *
     * @return array
     */
    public function additionalConditions($where = array())
    {
        $config = $this->config;
        $class = $this->config['class'];

        // These rules works only for descendants of modResource
        if (!in_array('modResource', $this->ancestry) || !empty($config['disableConditions'])) {
            return $where;
        }
        $time = microtime(true);

        $params = array(
            'resources' => 'id',
            'parents' => 'parent',
            'templates' => 'template',
            'showUnpublished' => 'published',
            'showHidden' => 'hidemenu',
            'showDeleted' => 'deleted',
            'hideContainers' => 'isfolder',
            'hideUnsearchable' => 'searchable',
            'context' => 'context_key',
        );

        // Exclude parameters that may already have been processed
        foreach ($params as $param => $field) {
            $found = false;
            if (isset($config[$param])) {
                foreach ($where as $k => $v) {
                    // Usual condition
                    if (!is_numeric($k) && strpos($k, $field) === 0 || strpos($k, $class . '.' . $field) !== false) {
                        $found = true;
                        break;
                    } // Array of conditions
                    elseif (is_numeric($k) && is_array($v)) {
                        foreach ($v as $k2 => $v2) {
                            if (strpos($k2, $field) === 0 || strpos($k2, $class . '.' . $field) !== false) {
                                $found = true;
                                break(2);
                            }
                        }
                    } // Raw SQL string
                    elseif (is_numeric($k) && strpos($v, $class) !== false && preg_match('/\b' . $field . '\b/i', $v)) {
                        $found = true;
                        break;
                    }
                }
                if ($found) {
                    unset($params[$param]);
                } else {
                    $params[$param] = $config[$param];
                }
            } else {
                unset($params[$param]);
            }
        }

        // Process the remaining parameters
        foreach ($params as $param => $value) {
            switch ($param) {
                case 'showUnpublished':
                    if (empty($value)) {
                        $where[$class . '.published'] = 1;
                    }
                    break;
                case 'showHidden':
                    if (empty($value)) {
                        $where[$class . '.hidemenu'] = 0;
                    }
                    break;
                case 'showDeleted':
                    if (empty($value)) {
                        $where[$class . '.deleted'] = 0;
                    }
                    break;
                case 'hideContainers':
                    if (!empty($value)) {
                        $where[$class . '.isfolder'] = 0;
                    }
                    break;
                case 'hideUnsearchable':
                    if (!empty($value)) {
                        $where[$class . '.searchable'] = 1;
                    }
                    break;
                case 'context':
                    if (!empty($value)) {
                        $context = array_map('trim', explode(',', $value));
                        if (!empty($context) && is_array($context)) {
                            if (count($context) == 1) {
                                $where[$class . '.context_key'] = $context[0];
                            } else {
                                $where[$class . '.context_key:IN'] = $context;
                            }
                        }
                    }
                    break;
                case 'resources':
                    if (!empty($value)) {
                        $resources = array_map('trim', explode(',', $value));
                        $resources_in = $resources_out = array();
                        foreach ($resources as $v) {
                            if (!is_numeric($v)) {
                                continue;
                            }
                            if ($v < 0) {
                                $resources_out[] = abs($v);
                            } else {
                                $resources_in[] = abs($v);
                            }
                        }
                        if (!empty($resources_in)) {
                            $where[$class . '.id:IN'] = $resources_in;
                        }
                        if (!empty($resources_out)) {
                            $where[$class . '.id:NOT IN'] = $resources_out;
                        }
                    }
                    break;
                case 'parents':
                    if (!empty($value)) {
                        $parents = array();
                        foreach ((array)$value as $parentValue) {
                            $parents = array_merge($parents, explode(',', trim((string)$parentValue)));
                        }
                        $parents = array_map('trim', $parents);
                        $parents_in = $parents_out = array();
                        foreach ($parents as $v) {
                            if (!is_numeric($v)) {
                                continue;
                            }
                            if ($v[0] == '-') {
                                $parents_out[] = abs($v);
                            } else {
                                $parents_in[] = abs($v);
                            }
                        }
                        $depth = (isset($config['depth']) && $config['depth'] !== '')
                            ? (int)$config['depth']
                            : 10;
                        if (!empty($depth) && $depth > 0) {
                            $pids = array();
                            $q = $this->modx->newQuery($class,
                                array('id:IN' => array_merge($parents_in, $parents_out)));
                            $q->select('id,context_key');
                            $tstart = microtime(true);
                            if ($q->prepare() && $q->stmt->execute()) {
                                $this->modx->queryTime += microtime(true) - $tstart;
                                $this->modx->executedQueries++;
                                while ($row = $q->stmt->fetch(PDO::FETCH_ASSOC)) {
                                    $pids[$row['id']] = $row['context_key'];
                                }
                            }
                            foreach ($pids as $k => $v) {
                                if (!is_numeric($k)) {
                                    continue;
                                } elseif (in_array($k, $parents_in)) {
                                    $parents_in = array_merge($parents_in,
                                        $this->modx->getChildIds($k, $depth, array('context' => $v)));
                                } else {
                                    $parents_out = array_merge($parents_out,
                                        $this->modx->getChildIds($k, $depth, array('context' => $v)));
                                }
                            }
                            if (empty($parents_in)) {
                                $parents_in = $this->modx->getChildIds(0, $depth,
                                    array('context' => $this->config['context']));
                            }
                        }
                        // Support of miniShop2 categories via SQL EXISTS
                        $isProduct = (
                            is_a($class, 'msProduct', true) &&
                            in_array('msCategory', $this->modx->classMap['modResource']) &&
                            empty($this->config['disableMS2'])
                        );
                        $memberTable = $isProduct ? $this->modx->getTableName('msCategoryMember') : '';
                        $targetAlias = str_replace('`', '``', $class);

                        // Add parent to conditions
                        if (!empty($parents_in)) {
                            $inList = implode(',', array_map('intval', $parents_in));
                            if ($isProduct && !empty($memberTable)) {
                                $parentCond = "`{$targetAlias}`.`parent` IN ({$inList})";
                                if (!empty($this->config['includeParents'])) {
                                    $parentCond .= " OR `{$targetAlias}`.`id` IN ({$inList})";
                                }
                                $existsCond = "EXISTS (SELECT 1 FROM {$memberTable} `cm` WHERE `cm`.`product_id` = `{$targetAlias}`.`id` AND `cm`.`category_id` IN ({$inList}))";
                                $where[] = "({$parentCond} OR {$existsCond})";
                            } elseif (!empty($this->config['includeParents'])) {
                                $where[] = array(
                                    $class . '.parent:IN' => $parents_in,
                                    'OR:' . $class . '.id:IN' => $parents_in,
                                );
                            } else {
                                $where[$class . '.parent:IN'] = $parents_in;
                            }
                        }

                        if (!empty($parents_out)) {
                            // Exclusions are independent, so they win when include/exclude overlap.
                            $outList = implode(',', array_map('intval', $parents_out));
                            if ($isProduct && !empty($memberTable)) {
                                $where[] = "`{$targetAlias}`.`parent` NOT IN ({$outList})";
                                $where[] = "NOT EXISTS (SELECT 1 FROM {$memberTable} `cmo` WHERE `cmo`.`product_id` = `{$targetAlias}`.`id` AND `cmo`.`category_id` IN ({$outList}))";
                                if (!empty($this->config['includeParents'])) {
                                    $where[] = "`{$targetAlias}`.`id` NOT IN ({$outList})";
                                }
                            } elseif (!empty($this->config['includeParents'])) {
                                $where[] = array(
                                    $class . '.parent:NOT IN' => $parents_out,
                                    'AND:' . $class . '.id:NOT IN' => $parents_out,
                                );
                            } else {
                                $where[$class . '.parent:NOT IN'] = $parents_out;
                            }
                        }
                    }
                    break;
                case 'templates':
                    if (!empty($value)) {
                        $templates = array_map('trim', explode(',', $value));
                        $templates_in = $templates_out = array();
                        foreach ($templates as $v) {
                            if (!is_numeric($v)) {
                                continue;
                            }
                            if ($v[0] == '-') {
                                $templates_out[] = abs($v);
                            } else {
                                $templates_in[] = abs($v);
                            }
                        }
                        if (!empty($templates_in)) {
                            $where[$class . '.template:IN'] = $templates_in;
                        }
                        if (!empty($templates_out)) {
                            $where[$class . '.template:NOT IN'] = $templates_out;
                        }
                    }
                    break;
            }
        }
        $this->config['where'] = $where;

        $this->addTime('Processed additional conditions', microtime(true) - $time);

        return $where;
    }


    /**
     * Convert tvFilters string to SQL and add to "where" condition
     * This algorithm taken from snippet getResources by opengeek
     */
    public function addTVFilters()
    {
        $time = microtime(true);

        if (empty($this->config['tvFilters'])) {
            return;
        }
        $tvFiltersAndDelimiter = $this->config['tvFiltersAndDelimiter'];
        $tvFiltersOrDelimiter = $this->config['tvFiltersOrDelimiter'];

        $tvFilters = array_map('trim', explode($tvFiltersOrDelimiter, $this->config['tvFilters']));
        $operators = array(
            '<=>' => '<=>',
            '===' => '=',
            '!==' => '!=',
            '<>' => '<>',
            '==' => 'LIKE',
            '!=' => 'NOT LIKE',
            '<<' => '<',
            '<=' => '<=',
            '=<' => '=<',
            '>>' => '>',
            '>=' => '>=',
            '=>' => '=>',
        );

        $includeTVs = !empty($this->config['includeTVs'])
            ? array_map('trim', explode(',', $this->config['includeTVs']))
            : array();
        $where = array();
        if (!empty($this->config['where'])) {
            $tmp = $this->config['where'];
            if (is_string($tmp) && ($tmp[0] == '{' || $tmp[0] == '[')) {
                $tmp = json_decode($tmp, true);
            }
            if (!is_array($tmp)) {
                $tmp = array($tmp);
            }
            $where = $tmp;
        }

        $conditions = array();
        $targetAlias = str_replace('`', '``', (string)$this->config['class']);
        $tvTable = null;
        foreach ($tvFilters as $tvFilter) {
            $condition = array();
            $filters = explode($tvFiltersAndDelimiter, $tvFilter);
            foreach ($filters as $filter) {
                $filter = trim($filter);
                if ($filter === '') {
                    continue;
                }
                $operator = '==';
                $sqlOperator = 'LIKE';
                $foundOperator = false;
                foreach ($operators as $op => $opSymbol) {
                    if (strpos($filter, $op, 1) !== false) {
                        $operator = $op;
                        $sqlOperator = $opSymbol;
                        $foundOperator = true;
                        break;
                    }
                }
                $name = '';
                $value = $filter;
                if ($foundOperator) {
                    $parts = array_map('trim', explode($operator, $filter));
                    $name = $parts[0];
                    $value = implode($operator, array_slice($parts, 1));
                }
                if ($foundOperator && $name !== '' && !preg_match('/^[\w-]+$/', $name) && preg_match('/\w/', $name)) {
                    // An operator with a malformed TV name is a wrong filter,
                    // not a bare value: fail loudly instead of matching any TV.
                    // Logged once per process, without the raw value.
                    if (!self::$warnedTvFiltersName) {
                        self::$warnedTvFiltersName = true;
                        $this->modx->log(modX::LOG_LEVEL_ERROR, '[pdoTools] &tvFilters has a malformed TV name; that condition was skipped. Use the bare value form without an operator to search any TV.');
                    }
                    continue;
                }
                if (!$foundOperator || !preg_match('/^[\w-]+$/', $name)) {
                    // Bare value: search it in any TV (see pdotools_prop_tvFilters).
                    if ($tvTable === null) {
                        $tvTable = $this->modx->getTableName('modTemplateVarResource') ?: '';
                    }
                    if ($tvTable === '') {
                        continue;
                    }
                    // Escape LIKE wildcards in the bare value so "%" / "_"
                    // cannot act as jokers; a trailing "%" keeps its
                    // documented prefix-search meaning.
                    $pattern = $filter;
                    $trailingWildcard = '';
                    if ($pattern !== '' && substr($pattern, -1) === '%') {
                        $trailingWildcard = '%';
                        $pattern = substr($pattern, 0, -1);
                    }
                    $pattern = str_replace(array('\\', '%', '_'), array('\\\\', '\\%', '\\_'), $pattern) . $trailingWildcard;
                    // Numeric bare values stay unquoted, as before.
                    $pattern = is_numeric($pattern) && $trailingWildcard === '' ? $pattern : $this->modx->quote($pattern);
                    $condition[] = "EXISTS (SELECT 1 FROM {$tvTable} `tvf` WHERE `tvf`.`contentid` = `{$targetAlias}`.`id` AND `tvf`.`value` LIKE {$pattern})";
                    continue;
                }
                if (!in_array($name, $includeTVs)) {
                    $includeTVs[] = $name;
                }
                if (!is_numeric($value)) {
                    $condition[] = $name . ' ' . $sqlOperator . ' ' . $this->modx->quote($value);
                } else {
                    $condition[] = $name . ' ' . $sqlOperator . ' ' . $value;
                }
            }
            if (!empty($condition)) {
                $conditions[] = implode(' AND ', $condition);
            }
        }
        if (!empty($conditions)) {
            $tvCondition = count($conditions) > 1
                ? '((' . implode(') OR (', $conditions) . '))'
                : $conditions[0];
            if (!in_array($tvCondition, $where, true)) {
                $where[] = $tvCondition;
            }
        }

        $this->config['includeTVs'] = implode(',', $includeTVs);
        $this->config['where'] = $where;
        $this->addTime('Added TVs filters', microtime(true) - $time);
    }


    /**
     * Replaces tv fields to full name format.
     * For example, field "test" will be replaced with "TVtest.value", if template variable "test" was joined in query.
     *
     * @param array $array Array for replacement
     *
     * @return array $sorts Array with replaced conditions
     */
    public function replaceTVCondition(array $array)
    {
        if (empty($this->config['tvsJoin'])) {
            return $array;
        }

        $time = microtime(true);
        $tvs = implode('|', array_map(static function ($tv) {
            return preg_quote($tv, '/');
        }, array_keys($this->config['tvsJoin'])));
        $tvPattern = '/`?\b(' . $tvs . ')\b`?/i';

        $sorts = array();
        foreach ($array as $k => $v) {
            $callback = function($matches) {
                return '`TV' . strtolower($matches[1]). '`.`value`';
            };
            if (is_numeric($k) && is_string($v)) {
                $tmp = preg_replace_callback($tvPattern, $callback, $v);
                $sorts[$k] = $tmp;
            } elseif (is_numeric($k) && is_array($v)) {
                $sorts[$k] = $this->replaceTVCondition($v);
            } else {
                $tmp = preg_replace_callback($tvPattern, $callback, $k);
                $sorts[$tmp] = $v;
            }
        }
        $this->addTime('Replaced TV conditions', microtime(true) - $time);

        return $sorts;
    }


    /**
     * Alias for getArray method
     *
     * @param $class
     * @param string $where
     * @param array $config
     *
     * @return array
     */
    public function getObject($class, $where = '', $config = array())
    {
        return $this->getArray($class, $where, $config);
    }


    /**
     * PDO replacement for modX::getObject()
     * Returns array instead of object
     *
     * @param $class
     * @param string $where
     * @param array $config
     *
     * @return array
     */
    public function getArray($class, $where = '', $config = array())
    {
        $config['limit'] = 1;
        $rows = $this->getCollection($class, $where, $config);

        return !empty($rows[0])
            ? $rows[0]
            : array();
    }


    /**
     * PDO replacement for modX::getCollection()
     *
     * @param $class
     * @param string $where
     * @param array $config
     *
     * @return array|boolean
     */
    public function getCollection($class, $where = '', $config = array())
    {
        /** @var pdoFetch $instance */
        $fqn = $this->modx->getOption('pdoFetch.class', null, 'pdotools.pdofetch', true);
        $path = $this->modx->getOption('pdofetch_class_path', null, MODX_CORE_PATH . 'components/pdotools/model/',
            true);
        if ($pdoClass = $this->modx->loadClass($fqn, $path, false, true)) {
            $instance = new $pdoClass($this->modx, $config);
        } else {
            return false;
        }

        $config['class'] = $class;
        $config['limit'] = !isset($config['limit'])
            ? 0
            : (int)$config['limit'];
        if (!empty($where)) {
            unset($config['where']);
            if (is_numeric($where)) {
                $where = array($instance->modx->getPK($class) => (int)$where);
            } elseif (is_string($where) && ($where[0] == '{' || $where[0] == '[')) {
                $where = json_decode($where, true);
            }
            if (!is_array($where)) {
                $where = array($where);
            }
            $config['where'] = $where;
        }

        $instance->setConfig($config, true);
        $instance->makeQuery();
        $instance->addTVFilters();
        $instance->addTVs();
        $instance->addJoins();
        $instance->addGrouping();
        $instance->addSelects();
        $instance->addWhere();
        $instance->addSort();
        $instance->prepareQuery();
        $instance->modx->exec('SET SQL_BIG_SELECTS = 1');
        $instance->addTime('SQL prepared <small>"' . $instance->query->toSQL() . '"</small>');

        $rows = '';
        $tstart = microtime(true);
        if ($instance->query->stmt->execute()) {
            $instance->addTime('SQL executed', microtime(true) - $tstart);
            $instance->modx->queryTime += microtime(true) - $tstart;
            $instance->modx->executedQueries++;
            $tstart = microtime(true);
            if (!$rows = $instance->query->stmt->fetchAll(PDO::FETCH_ASSOC)) {
                $rows = array();
            } else {
                $rows = $instance->checkPermissions($rows);
                $rows = $instance->cleanJoinedUserFields($rows);
                $rows = $instance->prepareRows($rows);
            }
            $instance->addTime('Total rows: ' . count($rows));
            $instance->addTime('Rows are fetched', microtime(true) - $tstart);
        } else {
            $errors = $instance->query->stmt->errorInfo();
            $instance->modx->log(modX::LOG_LEVEL_ERROR,
                '[pdoTools] Could not load collection of "' . $class . '": Error ' . $errors[0] . ': ' . $errors[2]);
            $instance->addTime('Could not process query, error #' . $errors[1] . ': ' . $errors[2]);
        }

        $this->modx->setPlaceholder('pdoTools.log', $instance->getTime());

        return $rows;
    }


    /**
     * Gets all of the child objects ids for a given object.
     *
     * @param string $class Object class
     * @param integer $id The object parent id for the starting node.
     * @param integer $depth How many levels max to search for children (default 10).
     * @param array $options An array of options, such as 'where','parent_field','depth', 'sortby' etc.
     *
     * @return array
     */
    public function getChildIds($class, $id, $depth = 10, array $options = array())
    {
        $ids = array();
        $where = isset($options['where']) && is_array($options['where'])
            ? $options['where']
            : array();
        $id_field = !empty($options['id_field'])
            ? $options['id_field']
            : 'id';
        $parent_field = !empty($options['parent_field'])
            ? $options['parent_field']
            : 'parent';
        if (empty($options['select'])) {
            $options['select'] = $id_field;
        }
        $options['return'] = 'ids';

        if ($id !== null && (int)$depth >= 1) {
            $where[$parent_field] = (int)$id;
            $children = $this->getCollection($class, $where, $options);
            foreach ($children as $child) {
                $ids[] = $child[$id_field];
                if ($tmp = $this->getChildIds($class, $child[$id_field], $depth - 1, $options)) {
                    $ids = array_merge($ids, $tmp);
                }
            }
        }

        return $ids;
    }

}
