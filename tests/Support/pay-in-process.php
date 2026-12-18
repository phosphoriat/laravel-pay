<?php

// CLI-only helper for concurrency tests.
declare(strict_types=1);

use App\Http\Controllers\PayExporterController;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! $app->environment('testing')) {
    exit(1);
}

[$connection, $tag, $userId, $dealId, $quoteId] = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config([
    'database.connections.concurrent' => $connection,
    'exporter.url' => 'https://bank.test',
    'exporter.token' => 'fake',
]);
DB::setDefaultConnection('concurrent');
DB::selectOne("SELECT set_config('application_name', ?, false)", [$tag]);
$request = Request::create("/deals/{$dealId}/pay", 'POST', ['quote_id' => $quoteId]);
$request->setUserResolver(fn () => User::findOrFail($userId));

try {
    $response = (new PayExporterController)($request, $dealId);
    echo json_encode([$response->status(), $response->getData()->payment_id], JSON_THROW_ON_ERROR);
} catch (HttpExceptionInterface $error) {
    echo json_encode([$error->getStatusCode(), null], JSON_THROW_ON_ERROR);
}
