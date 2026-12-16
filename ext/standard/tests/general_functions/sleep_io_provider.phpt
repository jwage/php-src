--TEST--
sleep(), usleep(), time_nanosleep() and time_sleep_until() wait through the provider's Timer, and without one are unchanged
--EXTENSIONS--
zend_test
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php

/* Calls $f, prints its result and whether it took at least $min and under $max milliseconds */
function check(string $label, callable $f, int $min, int $max): void {
    $start = hrtime(true);
    $result = $f();
    $ms = (hrtime(true) - $start) / 1e6;
    echo $label, ': ', json_encode($result), ' ', $ms >= $min && $ms < $max ? 'in time' : "out of time ($ms ms)", "\n";
}

function all(int $min, int $max): void {
    check('sleep(0)', fn () => sleep(0), 0, 100);
    check('usleep', fn () => usleep(100000), $min, $max);
    check('time_nanosleep', fn () => time_nanosleep(0, 100000000), $min, $max);
    check('time_sleep_until', fn () => time_sleep_until(microtime(true) + 0.1), $min, $max);
}

echo "No provider\n";
var_dump(zend_test_io_provider_active());
all(95, 3000);
check('sleep(1)', fn () => sleep(1), 995, 4000);

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
all(95, 3000);
check('sleep(1)', fn () => sleep(1), 995, 4000);
var_dump(zend_test_io_provider_stats()['calls']['timer']);
var_dump(array_unique(zend_test_io_provider_stats()['log']));

echo "A provider that completes the Timer\n";
zend_test_io_provider_answer('timer', 'done');
check('sleep', fn () => sleep(5), 0, 1000);
check('usleep', fn () => usleep(5000000), 0, 1000);
check('time_nanosleep', fn () => time_nanosleep(5, 0), 0, 1000);
check('time_sleep_until', fn () => time_sleep_until(microtime(true) + 5), 0, 1000);

echo "An interrupted Timer reports the time left\n";
zend_test_io_provider_answer('timer', 'interrupted');
check('sleep', fn () => sleep(2), 0, 1000);
$left = time_nanosleep(0, 800000000);
var_dump(is_array($left), $left['seconds'], $left['nanoseconds'] > 700000000, $left['nanoseconds'] <= 800000000);
check('usleep', fn () => usleep(5000000), 0, 1000);

echo "A cancelled wait leaves the exception\n";
zend_test_io_provider_answer('timer', 'throw');
foreach ([
    'sleep' => fn () => sleep(1),
    'usleep' => fn () => usleep(1000),
    'time_nanosleep' => fn () => time_nanosleep(1, 0),
    'time_sleep_until' => fn () => time_sleep_until(microtime(true) + 1),
] as $name => $f) {
    try {
        $f();
        echo "$name: no exception\n";
    } catch (Exception $e) {
        echo $name, ': ', get_class($e), ': ', $e->getMessage(), "\n";
    }
}

zend_test_io_provider_uninstall();
echo "Uninstalled\n";
check('usleep', fn () => usleep(100000), 95, 3000);
?>
--EXPECT--
No provider
bool(false)
sleep(0): 0 in time
usleep: null in time
time_nanosleep: true in time
time_sleep_until: true in time
sleep(1): 0 in time
A provider that leaves the wait to the core
sleep(0): 0 in time
usleep: null in time
time_nanosleep: true in time
time_sleep_until: true in time
sleep(1): 0 in time
int(5)
array(1) {
  [0]=>
  string(5) "timer"
}
A provider that completes the Timer
sleep: 0 in time
usleep: null in time
time_nanosleep: true in time
time_sleep_until: true in time
An interrupted Timer reports the time left
sleep: 2 in time
bool(true)
int(0)
bool(true)
bool(true)
usleep: null in time
A cancelled wait leaves the exception
sleep: Exception: zend_test IO provider cancelled the operation
usleep: Exception: zend_test IO provider cancelled the operation
time_nanosleep: Exception: zend_test IO provider cancelled the operation
time_sleep_until: Exception: zend_test IO provider cancelled the operation
Uninstalled
usleep: null in time
