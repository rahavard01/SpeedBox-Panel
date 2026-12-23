<?php

// The socket target is an isolated loopback ingress. The production TLS/SNI,
// signed DNS transaction and certificate checks run unmodified.
require __DIR__.'/../../app/Services/SmartDnsProfileProbe.php';

[$script, $host, $loopback, $key, $port] = $argv;
if (!in_array($loopback, ['127.64.1.10', '127.64.1.11', '::1'], true)) exit(2);
$probe = new \App\Services\SmartDnsProfileProbe();
$exchange = new ReflectionMethod($probe, 'exchange');
exit($exchange->invoke($probe, $host, $loopback, $key, (int) $port) ? 0 : 1);
