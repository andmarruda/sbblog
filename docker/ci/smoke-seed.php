<?php

/**
 * Runs inside the production image during docker/ci/smoke.sh (no dev dependencies, so no
 * factories). Uses the app's own actions to set up one blog that pushes to the webhook receiver
 * and one pull frontend with a known token, then publishes two articles.
 *
 * Prints one JSON line: {"blog_id": "...", "token": "sbf_..."}.
 */

use App\Actions\Blogs\CreateBlog;
use App\Actions\Content\ArticleEditor;
use App\Actions\Workspaces\CreateWorkspace;
use App\Enums\StoreAdapter;
use App\Enums\TransportDriver;
use App\Models\Language;
use App\Models\User;
use App\Support\SyncToken;
use Illuminate\Contracts\Console\Kernel;

require '/var/www/html/vendor/autoload.php';

$app = require '/var/www/html/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$user = User::query()->create([
    'name' => 'Smoke Test',
    'email' => 'smoke@example.com',
    'password' => bin2hex(random_bytes(16)),
]);
$user->forceFill(['email_verified_at' => now()])->save();

$workspace = app(CreateWorkspace::class)->handle($user, 'Smoke');
$blog = app(CreateBlog::class)->handle($workspace, $user, 'Smoke Blog', (string) Language::query()->where('code', 'pt-BR')->value('id'));

$blog->eventTransports()->create([
    'driver' => TransportDriver::Webhook,
    'config' => ['url' => (string) getenv('SMOKE_WEBHOOK_URL'), 'secret' => 'smoke-secret'],
    'enabled' => true,
    'last_dispatched_sequence' => (int) $blog->event_sequence,
]);

$token = SyncToken::generate();
$blog->frontends()->create([
    'name' => 'smoke-frontend',
    'base_url' => 'https://smoke.example.com',
    'store_adapter' => StoreAdapter::Sqlite,
    'sync_token_hash' => SyncToken::hash($token),
]);

$editor = app(ArticleEditor::class);
foreach (['Primeiro artigo', 'Segundo artigo'] as $title) {
    $editor->publish($editor->create($blog, $user, $title), $user);
}

echo json_encode(['blog_id' => $blog->id, 'token' => $token]).PHP_EOL;
