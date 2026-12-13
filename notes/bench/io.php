<?php
// streams/IO microbench: prints seconds per test
$f='/tmp/io100k.bin'; if(!file_exists($f)) file_put_contents($f, random_bytes(102400));
function t($name,$fn){ $s=hrtime(true); $fn(); printf("%s %.4f\n",$name,(hrtime(true)-$s)/1e9); }
t('fgc100k_x1e5', function() use($f){ for($i=0;$i<100000;$i++) file_get_contents($f); });
t('fread_loop', function() use($f){ for($i=0;$i<20000;$i++){ $h=fopen($f,'r'); while(!feof($h)) fread($h,8192); fclose($h);} });
t('fwrite_loop', function(){ $b=str_repeat('x',4096); for($j=0;$j<25;$j++){ $h=fopen('/tmp/io-w.bin','w'); for($i=0;$i<8000;$i++) fwrite($h,$b); fclose($h);} unlink('/tmp/io-w.bin'); });
t('sock_connect_x2e4', function(){
  $srv=stream_socket_server('tcp://127.0.0.1:0',$e,$s); $addr=stream_socket_get_name($srv,false);
  $pid=pcntl_fork(); if($pid==0){ for($i=0;$i<20000;$i++){ $c=@stream_socket_accept($srv,5); if($c) fclose($c);} exit(0);}
  for($i=0;$i<20000;$i++){ $c=stream_socket_client("tcp://$addr",$e,$s,5); fclose($c);} pcntl_waitpid($pid,$st); });
t('gethostbyname_num', function(){ for($i=0;$i<1000000;$i++) gethostbyname('127.0.0.1'); });
t('flock', function(){ $h=fopen('/tmp/io-l.bin','c'); for($i=0;$i<500000;$i++){ flock($h,LOCK_EX); flock($h,LOCK_UN);} fclose($h); });
t('usleep0', function(){ for($i=0;$i<50000;$i++) usleep(0); });
