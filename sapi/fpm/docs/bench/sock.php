<?php // 20000 stream_socket_client connects to a local forking-free accept loop, unix-stream-free: tcp loopback
$N=(int)($argv[1]??20000);
$srv=stream_socket_server('tcp://127.0.0.1:0',$e,$s); $addr=stream_socket_get_name($srv,false);
$pid=pcntl_fork(); if($pid==0){ for($i=0;$i<$N;$i++){ $c=@stream_socket_accept($srv,5); if($c) fclose($c);} exit(0);}
$t=hrtime(true); for($i=0;$i<$N;$i++){ $c=stream_socket_client("tcp://$addr",$e,$s,5); fclose($c);} pcntl_waitpid($pid,$st);
printf("sock_connect_x%d %.4f\n",$N,(hrtime(true)-$t)/1e9);
