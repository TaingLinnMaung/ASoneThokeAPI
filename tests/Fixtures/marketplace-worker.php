<?php

use App\Models\Asset;
use App\Models\Order;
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
    if ($input['operation'] === 'initiate-asset') {
        config([
            'assets.user_quota_bytes' => $input['quota'],
            'assets.global_quota_bytes' => $input['quota'],
            'filesystems.disks.r2.key' => 'test-key',
            'filesystems.disks.r2.secret' => 'test-secret',
            'filesystems.disks.r2.bucket' => 'test-bucket',
            'filesystems.disks.r2.endpoint' => 'https://test.r2.cloudflarestorage.com',
        ]);
        $result = app(App\Services\Assets\AssetUploadService::class)->initiate($user, [
            'filename' => 'notes.txt', 'mime_type' => 'text/plain', 'expected_size_bytes' => 12,
        ]);
        echo json_encode(['status' => 201, 'asset_id' => $result['asset']->id]);
    } elseif ($input['operation'] === 'complete-asset') {
        config(['filesystems.disks.local.root' => $input['storage']]);
        $asset = app(App\Services\Assets\AssetUploadService::class)->complete(Asset::findOrFail($input['asset_id']));
        echo json_encode(['asset_id' => $asset->id, 'asset_status' => $asset->status->value]);
    } elseif (in_array($input['operation'], ['approve', 'reject'], true)) {
        $order = Order::findOrFail($input['order_id']);
        $service = app(CheckoutService::class);
        $decided = $input['operation'] === 'approve'
            ? $service->approve($user, $order)
            : $service->reject($user, $order);
        echo json_encode(['status' => 200, 'decision' => $decided->status->value]);
    } elseif ($input['operation'] === 'checkout') {
        $result = app(CheckoutService::class)->checkout($user, $input['product_id'], $input['key']);
        echo json_encode(['status' => $result['created'] ? 201 : 200, 'order_id' => $result['order']->id]);
    } else {
        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');
        config(['marketplace.seller_quota_bytes' => $input['quota'], 'filesystems.disks.marketplace.root' => $input['storage']]);
        $file = new UploadedFile($input['file'], 'chapter.pdf', 'application/pdf', null, true);
        $asset = app(AssetUploadService::class)->upload(Product::findOrFail($input['product_id']), $file, ['title' => 'Chapter', 'kind' => 'file']);
        echo json_encode(['asset_id' => $asset->id, 'asset_status' => $asset->status->value]);
    }
} catch (HttpResponseException $exception) {
    echo json_encode(['status' => $exception->getResponse()->getStatusCode()]);
} catch (HttpExceptionInterface $exception) {
    echo json_encode(['status' => $exception->getStatusCode()]);
} catch (ValidationException $exception) {
    echo json_encode(['status' => $exception->status, 'message' => $exception->getMessage()]);
}
