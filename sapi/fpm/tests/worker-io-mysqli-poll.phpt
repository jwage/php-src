--TEST--
FPM: worker mode - mysqli_poll() lets the other requests run
--SKIPIF--
<?php
include "skipif.inc";
require_once "worker-io.inc";
if (PHP_OS_FAMILY !== 'Linux' || !extension_loaded('mysqli')) die("skip Linux with mysqli");
if (!getenv('MYSQL_TEST_HOST')) die("skip MYSQL_TEST_HOST is not set (needs a MySQL server)");
mysqli_report(MYSQLI_REPORT_OFF);
if (!@mysqli_connect(getenv('MYSQL_TEST_HOST'), getenv('MYSQL_TEST_USER') ?: 'root', getenv('MYSQL_TEST_PASSWD') ?: '', getenv('MYSQL_TEST_DB') ?: 'test', (int) (getenv('MYSQL_TEST_PORT') ?: 3306))) die("skip cannot connect to the MySQL server");
?>
--FILE--
<?php

require_once "worker-io.inc";

$conn = var_export([getenv('MYSQL_TEST_HOST'), getenv('MYSQL_TEST_USER') ?: 'root', getenv('MYSQL_TEST_PASSWD') ?: '', getenv('MYSQL_TEST_DB') ?: 'test', (int) (getenv('MYSQL_TEST_PORT') ?: 3306)], true);

$r = worker_io_overlap('
    $c = ' . $conn . ';
    $a = new mysqli($c[0], $c[1], $c[2], $c[3], $c[4]);
    $b = new mysqli($c[0], $c[1], $c[2], $c[3], $c[4]);
    $a->query("SELECT SLEEP(2), 1", MYSQLI_ASYNC);
    $b->query("SELECT SLEEP(1), 2", MYSQLI_ASYNC);
    $done = [];
    while (count($done) < 2) {
        $read = $error = $reject = array_filter([$a, $b], fn ($l) => !in_array($l, $done, true));
        if (mysqli_poll($read, $error, $reject, 10) < 1) {
            echo "poll failed";
            break;
        }
        foreach ($read as $link) {
            $res = $link->reap_async_query();
            echo $res->fetch_row()[1];
            $done[] = $link;
        }
    }
');
echo 'order of completion: ', $r['slow'], "\n";
echo 'other request served meanwhile: ', worker_io_served_meanwhile($r), "\n";

?>
Done
--EXPECT--
order of completion: 21
other request served meanwhile: yes
Done
--CLEAN--
<?php
require_once "tester.inc";
FPM\Tester::clean();
?>
