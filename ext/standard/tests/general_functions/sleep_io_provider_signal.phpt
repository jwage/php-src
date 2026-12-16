--TEST--
sleep() and time_nanosleep() report the time a signal cut off, time_sleep_until() goes on, with and without a provider
--EXTENSIONS--
zend_test
pcntl
--SKIPIF--
<?php if (!function_exists('zend_test_io_provider_install')) die('skip no IO hooks'); ?>
--FILE--
<?php

pcntl_async_signals(true);
$signals = 0;
pcntl_signal(SIGALRM, function () use (&$signals) { $signals++; });

function run(): void {
    global $signals;

    // cut short after a second: what was not slept is reported
    $signals = 0;
    pcntl_alarm(1);
    $start = hrtime(true);
    // how the libc rounds what is left differs: one or two seconds
    $left = sleep(3);
    var_dump($left >= 1 && $left <= 2);
    var_dump($signals, (hrtime(true) - $start) / 1e6 < 2500);

    $signals = 0;
    pcntl_alarm(1);
    $left = time_nanosleep(3, 0);
    var_dump(is_array($left), $left['seconds'] >= 1, $left['seconds'] <= 2, $signals);

    // not cut short: complete
    var_dump(sleep(0), time_nanosleep(0, 20000000));

    // time_sleep_until() waits for the time whatever interrupts it
    $signals = 0;
    pcntl_alarm(1);
    $start = hrtime(true);
    var_dump(time_sleep_until(microtime(true) + 1.4));
    var_dump((hrtime(true) - $start) / 1e6 >= 1395, $signals);
}

echo "No provider\n";
run();

echo "A provider that leaves the wait to the core\n";
zend_test_io_provider_install();
run();
var_dump(zend_test_io_provider_stats()['calls']['timer'] >= 5);
zend_test_io_provider_uninstall();
?>
--EXPECT--
No provider
bool(true)
int(1)
bool(true)
bool(true)
bool(true)
bool(true)
int(1)
int(0)
bool(true)
bool(true)
bool(true)
int(1)
A provider that leaves the wait to the core
bool(true)
int(1)
bool(true)
bool(true)
bool(true)
bool(true)
int(1)
int(0)
bool(true)
bool(true)
bool(true)
int(1)
bool(true)
