<?php
namespace Illuminate\Validation {class ValidationException extends \RuntimeException {}}
namespace App\Support {class NetworkTunnelRules {const GOST_VERSION='3.3.3';const VERSIONS=[self::GOST_VERSION];static function fail($key,$message){throw new \Illuminate\Validation\ValidationException($message);}}}
namespace App\Models {class ManagedServer {public string $name='fixture';function __construct(public int $id,public string $host,public int $machine_id){}}}
namespace {
 require dirname(__DIR__,2).'/app/Services/NetworkTunnelManager.php';require dirname(__DIR__,2).'/app/Services/NetworkTunnelTest.php';
 $rows=(new App\Services\NetworkTunnelTest)->candidates('gost',new App\Models\ManagedServer(1,'192.0.2.1',1),new App\Models\ManagedServer(15,'192.0.2.2',15),new App\Services\NetworkTunnelManager);
 if(array_column($rows,'transport')!==['tcp','grpc']||array_column($rows,'version')!==['3.3.3','3.3.3'])throw new RuntimeException('Missing GOST 3.3.3 candidate');
 if(array_column($rows,'id')!==['gost:3.3.3:ipv4','gost:3.3.3:ipv4:grpc'])throw new RuntimeException('Incorrect candidate receipt IDs');
 if(array_filter($rows,fn($r)=>$r['selectable']))throw new RuntimeException('Untested candidate selectable');
 echo "TUNNEL CANDIDATES: GOST 3.3.3 direct and gRPC receipts passed\n";
}
