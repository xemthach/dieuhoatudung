<?php

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! app()->environment('local') || config('database.connections.mysql.host') !== '127.0.0.1') throw new RuntimeException('Local only.');
$user = App\Models\User::role('super_admin')->firstOrFail();
config(['session.driver' => 'array']);
Illuminate\Support\Facades\Auth::setUser($user);
$request = Illuminate\Http\Request::create('/admin/catalogue-dossier', 'GET');
$response = $app->make(Illuminate\Contracts\Http\Kernel::class)->handle($request);
$body = $response->getContent();
$result = ['status' => $response->getStatusCode(), 'has_title' => str_contains($body, 'Hồ sơ catalogue sản phẩm'), 'has_503' => str_contains($body, 'Service Unavailable')];
echo json_encode($result), PHP_EOL;
exit($result['status'] === 200 && $result['has_title'] && ! $result['has_503'] ? 0 : 1);
