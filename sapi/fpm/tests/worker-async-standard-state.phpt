--TEST--
FPM: worker mode - overlapping requests have their own strtok() position, usort() callback and serialize() state
--SKIPIF--
<?php include "skipif.inc"; if (PHP_OS_FAMILY !== 'Linux') die("skip Linux"); ?>
--FILE--
<?php

require_once "tester.inc";

$script = __DIR__ . '/worker-async-standard-state.worker.src.php';
file_put_contents($script, <<<'PHP'
<?php
class Slow {
    public $name;
    public function __construct($name) { $this->name = $name; }
    public function __wakeup() { usleep(80000); }
}

while (php_worker_handle_request(function () {
    if ($_GET['who'] === 'first') {
        $one = strtok('a1,a2,a3', ',');
        usleep(100000);
        $data = [3, 1, 2];
        /* every comparison waits: the other request sorts meanwhile */
        usort($data, function ($x, $y) { usleep(60000); return $x <=> $y; });
        /* __wakeup() waits in the middle of unserialize(): the other one unserializes meanwhile.
         * The same object twice is a back-reference (r:) that must resolve to the one object */
        $same = new Slow('x');
        $objects = unserialize(serialize([$same, $same]));
        echo json_encode([$one, strtok(','), strtok(','), $data, $objects[0] === $objects[1]]);
        return;
    }
    usleep(20000);
    strtok('b1,b2', ',');
    usleep(100000);
    $data = [3, 1, 2];
    usort($data, function ($x, $y) { usleep(40000); return $y <=> $x; });
    $objects = unserialize(serialize([new Slow('y'), new Slow('z')]));
    echo json_encode([$data, $objects[0]->name . $objects[1]->name]);
})) {
}
PHP);

$cfg = <<<EOT
[global]
error_log = {{FILE:LOG}}
[unconfined]
listen = {{ADDR}}
pm = static
pm.max_children = 1
catch_workers_output = yes
worker.script = $script
worker.concurrency = 2
EOT;

$tester = new FPM\Tester($cfg);
$tester->start();
$tester->expectLogStartNotices();

[$first, $other] = $tester->multiRequest([['query' => 'who=first'], ['query' => 'who=other']], readTimeout: 15000);
echo 'first: ', $first->getBody(), "\n";
echo 'other: ', $other->getBody(), "\n";

$tester->terminate();
$tester->expectLogTerminatingNotices();
$tester->close();

?>
Done
--EXPECT--
first: ["a1","a2","a3",[1,2,3],true]
other: [[3,2,1],"yz"]
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
@unlink(__DIR__ . '/worker-async-standard-state.worker.src.php');
?>
