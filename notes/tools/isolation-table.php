<?php
/*
 * Prints the per-module table of ISOLATION.md from the request state registry
 * (php_request_state_register()), so the document cannot claim more than the code.
 *
 *   php -d extension=zend_test sapi/fpm/docs/isolation-table.php            # print
 *   php -d extension=zend_test sapi/fpm/docs/isolation-table.php --check     # compare with ISOLATION.md
 *   php -d extension=zend_test sapi/fpm/docs/isolation-table.php --update    # rewrite it in ISOLATION.md
 *
 * Run it with every extension the table should describe loaded. The table sits
 * between the markers below in ISOLATION.md; --check compares the entries (names,
 * kinds and scopes), not the wording of the descriptions' build-specific parts.
 */

if (!function_exists('zend_test_request_state_registry')) {
    fwrite(STDERR, "needs the zend_test extension\n");
    exit(2);
}

$kinds = [
    'isolated' => 'saved when the request waits, restored when it resumes',
    'shared' => 'shared on purpose: one copy for the process, put back when a request ends and no other is in flight',
    'reset' => 'not switched: put back when a request ends',
];

$rows = ["| Entry | Kind | Scope | End of request | What it holds |", "|---|---|---|---|---|"];
foreach (zend_test_request_state_registry() as $entry) {
    $rows[] = sprintf('| `%s` | %s | %s | %s | %s |', $entry['name'], $entry['kind'], $entry['scope'],
        $entry['reset'] ? 'reset hook' : 'none', str_replace('|', '/', $entry['description']));
}
$table = implode("\n", $rows) . "\n";

$begin = '<!-- registry-table:begin -->';
$end = '<!-- registry-table:end -->';
$path = getenv('ISOLATION_MD') ?: __DIR__ . '/ISOLATION.md';
$doc = file_get_contents($path);
$block = "$begin\n$table$end";

if (in_array('--update', $argv, true)) {
    $doc = preg_match('/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s', $doc)
        ? preg_replace_callback('/' . preg_quote($begin, '/') . '.*?' . preg_quote($end, '/') . '/s', fn() => $block, $doc)
        : rtrim($doc) . "\n";
    file_put_contents($path, $doc);
} elseif (in_array('--check', $argv, true)) {
    preg_match_all('/^\| `([^`]+)` \| (\w+) \| (\w+) \|/m', $doc, $documented, PREG_SET_ORDER);
    $documented = array_column($documented, null, 1);
    $documented = array_map(fn($row) => "$row[2]/$row[3]", $documented);
    $actual = [];
    foreach (zend_test_request_state_registry() as $entry) {
        $actual[$entry['name']] = "{$entry['kind']}/{$entry['scope']}";
    }
    $bad = 0;
    foreach ($actual as $name => $kind) {
        if (($documented[$name] ?? null) !== $kind) {
            echo "$name: documented as " . ($documented[$name] ?? 'missing') . ", registered as $kind\n";
            $bad++;
        }
    }
    foreach (array_diff_key($documented, $actual) as $name => $kind) {
        echo "$name: documented, not registered in this build (extension not loaded?)\n";
        $bad++;
    }
    echo $bad ? "$bad difference(s)\n" : "ok\n";
    exit($bad ? 1 : 0);
} else {
    echo $table;
}
