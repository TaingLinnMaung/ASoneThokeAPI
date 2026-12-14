<?php

use App\Models\Product;
use App\Models\User;
use App\Services\AssetUploadService;
use App\Services\CheckoutService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (! str_ends_with($input['database']['database'], '_test')) {
    throw new RuntimeException('Concurrency workers require an isolated test database.');
}
config(['database.default' => 'pgsql', 'database.connections.pgsql' => $input['database'],
    'queue.default' => 'database', 'cache.default' => 'array']);
DB::purge('pgsql');
DB::statement("SET application_name = 'marketplace_test_worker'");
try {
    $user = User::findOrFail($input['user_id']);
    if ($input['operation'] === 'checkout') {
        $result = app(CheckoutService::class)->checkout($user, $input['product_id'], $input['key']);
        echo json_encode(['status' => $result['created'] ? 201 : 200, 'order_id' => $result['order']->id]);
    } else {
        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');
        config(['marketplace.seller_quota_bytes' => $input['quota'], 'filesystems.disks.marketplace.root' => $input['storage']]);
        $file = new UploadedFile($input['file'], 'chapter.pdf', 'application/pdf', null, true);
        $asset = app(AssetUploadService::class)->upload(Product::findOrFail($input['product_id']), $file, ['title' => 'Chapter', 'kind' => 'file']);
        echo json_encode(['status' => 202, 'asset_id' => $asset->id]);
    }
} catch (HttpResponseException $exception) {
    echo json_encode(['status' => $exception->getResponse()->getStatusCode()]);
} catch (HttpExceptionInterface $exception) {
    echo json_encode(['status' => $exception->getStatusCode()]);
} catch (ValidationException $exception) {
    echo json_encode(['status' => 422]);
}
