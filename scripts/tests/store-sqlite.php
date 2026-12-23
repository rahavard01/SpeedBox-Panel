<?php

use App\Http\Controllers\Api\StoreController;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Validation\ValidationException;

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = new Application($root);
Facade::setFacadeApplication($app);
$db = new Manager($app);
$db->addConnection(['driver'=>'sqlite','database'=>':memory:']);
$db->setAsGlobal();
$db->bootEloquent();
$app->instance('db', $db->getDatabaseManager());
$app->bind('db.schema', fn () => $db->schema());
$app->instance('log', new Psr\Log\NullLogger());
$app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'fa'));
$app->instance('validator', new Illuminate\Validation\Factory($app['translator'], $app));
Request::macro('validate', function ($rules) {
    return app('validator')->make($this->all(), $rules)->validate();
});
$checks=0;
function same($actual, $expected): void
{
    global $checks;
    ++$checks;
    if ($actual !== $expected) throw new RuntimeException("Check $checks failed: ".json_encode([$actual,$expected]));
}
function rejects(Closure $action): void
{
    try { $action(); } catch (ValidationException $e) { same(true,true); return; }
    throw new RuntimeException('Expected rejection');
}
function product(array $changes=[]): int
{
    $request=Request::create('/store/products','POST',$changes+[
        'title'=>'اشتراک','category'=>'نرم‌افزار','kind'=>'text','cost'=>2000000,
        'threshold'=>3,'partners'=>true,'partner_ids'=>[],'sale_partners'=>true,'sale_partner_ids'=>[],
    ]);
    return (new StoreController)->product($request)['id'];
}
