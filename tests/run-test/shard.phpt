--TEST--
--shard splits the selected tests into disjoint slices that together cover all tests
--ENV--
TEST_PHP_FORK_SERVER=0
--FILE--
<?php
function runTests(array $arguments): array
{
    $command = [
        getenv('TEST_PHP_EXECUTABLE'),
        '-n',
        dirname(__DIR__, 2) . '/run-tests.php',
        '-n',
        '-j1',
        '--no-progress',
        '--no-color',
        ...$arguments,
    ];
    $environment = [
        'PATH' => getenv('PATH'),
        'TEST_PHP_EXECUTABLE' => getenv('TEST_PHP_EXECUTABLE'),
        'TEST_PHP_FORK_SERVER' => '0',
    ];
    foreach (['SystemRoot', 'TEMP', 'TMPDIR'] as $name) {
        if (($value = getenv($name)) !== false) {
            $environment[$name] = $value;
        }
    }

    $process = proc_open(
        $command,
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        $environment,
    );
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);

    preg_match_all('/^PASS .*\[.*?([^\/\\\\]+)[\/\\\\]([^\/\\\\]+\.phpt)\]/m', $output, $matches, PREG_SET_ORDER);
    $tests = array_map(fn($match) => "$match[1]/$match[2]", $matches);
    sort($tests);
    return [$tests, $output];
}

$root = __DIR__ . '/shard_' . getmypid();
// Directories of different sizes: 5, 3, 3, 1, 1.
foreach (['a' => 5, 'b' => 3, 'c' => 3, 'd' => 1, 'e' => 1] as $dir => $count) {
    mkdir("$root/$dir", 0777, true);
    for ($i = 1; $i <= $count; $i++) {
        file_put_contents("$root/$dir/t$i.phpt", "--TEST--\n$dir $i\n--FILE--\n<?php echo \"ok\\n\"; ?>\n--EXPECT--\nok\n");
    }
}

[$all] = runTests([$root]);
echo count($all), " tests in total\n";

$union = [];
$sizes = [];
foreach ([1, 2, 3] as $index) {
    [$slice] = runTests(['--shard', "$index/3", $root]);
    $sizes[] = count($slice);
    $union = array_merge($union, $slice);
    // Tests of one directory stay together.
    echo "slice $index directories: ", implode(',', array_unique(array_map('dirname', $slice))), "\n";
}
sort($union);
var_dump($union === $all);
echo implode(',', $sizes), "\n";

foreach (['0/3', '4/3', '1/0', 'x', ''] as $invalid) {
    [, $output] = runTests(['--shard', $invalid, $root]);
    echo str_contains($output, 'is not a valid shard') ? "rejected\n" : "accepted '$invalid'\n";
}

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($root);
?>
--EXPECT--
13 tests in total
slice 1 directories: a
slice 2 directories: b,d
slice 3 directories: c,e
bool(true)
5,4,4
rejected
rejected
rejected
rejected
rejected
