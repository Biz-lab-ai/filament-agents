# Installing the Biz Lab AI build

This build adds operator screens to the assistant: AI providers with their keys, the chain of models the assistant tries in order, and AI limits. The general guide is the author's [docs/installation.md](https://github.com/Biz-lab-ai/filament-agents/blob/bizai-v1.21.0/docs/installation.md); this page is the whole path for a SaaS with an admin panel and a customer panel.

You need PHP 8.3+, Laravel 13, a Filament 5 panel, a queue worker, and Node.js to build the panel theme.

## 1. Packages

Add both repositories to the application's `composer.json` and require the two branches under the author's version numbers. Inline aliases work only in the root `composer.json`.

```bash
composer config repositories.packstub-agents vcs https://github.com/Biz-lab-ai/agents
composer config repositories.packstub-filament-agents vcs https://github.com/Biz-lab-ai/filament-agents
composer require "packstub/agents:dev-bizai-v1.15.0 as 1.15.0" "packstub/filament-agents:dev-bizai-v1.21.0 as 1.21.0"
```

Commit `composer.lock`: it pins the exact commits. The `v1.21.0-bizai.N` tags mark our releases for people; Composer does not read them as versions.

If Composer refuses Filament because of the `openspout/openspout` security advisory (no fixed 4.x release as of December 2026), install the fixed 5.x under an alias:

```bash
composer require "openspout/openspout:5.16.2 as 4.33.0"
```

Filament's own XLSX export is written for 4.x, so test your exports after this.

## 2. Config, tables and assets

```bash
php artisan packstub-agents:install
php artisan vendor:publish --tag=sanctum-migrations
php artisan migrate
php artisan filament:assets
```

The first command publishes `config/packstub-agents.php` and creates `app/Ai/Agents/Assistant.php`. The Sanctum table is for external agents over MCP. If you do not need them, skip that command and set `AGENT_MCP_ENABLED=false`.

In an app with a database per tenant, set `run_migrations` and `limits_connection` before you migrate: see the author's [Tenancy](https://github.com/Biz-lab-ai/filament-agents/blob/bizai-v1.21.0/docs/tenancy.md) page. The catalog tables `agent_providers` and `agent_models` use the same connection as `agent_limits`, so they belong in the central database too.

## 3. Admin panel

No chat here, only the operator's screens.

```php
use Packstub\FilamentAgents\AgentsPlugin;

->plugin(
    AgentsPlugin::make()
        ->chat(false)
        ->agentAccess(false)
        ->limits(authorize: fn (): bool => (bool) auth()->user()?->is_admin)
        ->catalog()
        ->turnLog(),
)
```

Always pass `authorize`. Without it nobody can open the provider and chain screens, while the limits and the turn log are open to everyone who can enter the panel.

## 4. Customer panel

The user model implements Filament's `FilamentUser` and `HasTenants` and uses Sanctum's `HasApiTokens`. `canAccessPanel()` must keep customers out of the admin panel, and `canAccessTenant()` must check membership: the plugin asks both on the queue worker and over MCP as well.

```php
use App\Ai\Agents\Assistant;
use App\Models\Team;
use Packstub\FilamentAgents\AgentsPlugin;

->tenant(Team::class, slugAttribute: 'slug')
->plugin(
    AgentsPlugin::make()
        ->name('Ask Acme')
        ->agent(Assistant::class)
        ->tools([])
        ->authorizeUsing(fn (string $ability): bool => (bool) auth()->user()?->can($ability)),
)
```

- `tools([])` starts a chat without actions. Add your tool classes there, or pass a server class with `->server()`.
- `authorizeUsing()` decides every tool ability for the current person.
- With tenancy, set `'path' => 'mcp/{tenant}'` in the `mcp` section of `config/packstub-agents.php`.
- `->dictation()` adds the microphone. It needs `ffmpeg` (`AGENT_DICTATION_FFMPEG`, `/usr/bin/ffmpeg` by default) and a step under "Voice" in the assistant chain.

## 5. Theme

The chat needs a custom theme on the customer panel. If there is none, create it with `php artisan make:filament-theme`. Add the plugin's views to its CSS file and build:

```css
@source '../../../../vendor/packstub/filament-agents/resources/views';
```

```bash
npm run build
```

## 6. Queue

A queued job writes each answer, so a worker must be running.

```dotenv
AGENT_JOB_TIMEOUT=600
DB_QUEUE_RETRY_AFTER=660
```

`retry_after` of the queue connection must be longer than the job timeout, or a second worker takes the same question while the first is still answering. For Redis the variable is `REDIS_QUEUE_RETRY_AFTER`. To use a separate queue, set `AGENT_QUEUE_CONNECTION` and `AGENT_QUEUE`. `AGENT_TURN_DRIVER=sync` answers without a worker and is meant for local work.

Schedule the cleanup of old records in `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('model:prune', ['--model' => [
    \Packstub\Agents\Models\AgentTurn::class,
    \Packstub\Agents\Models\AgentToolCall::class,
]])->daily();
```

## 7. Encryption key

Provider keys are stored encrypted with `APP_KEY`. Back it up with the database: without it the saved keys cannot be read. When you rotate it, put the old key in `APP_PREVIOUS_KEYS`.

## 8. First answer

1. In the admin panel open **AI providers** and add a provider with its key.
2. Open **Assistant chain** and add a step under "Chat": the provider, the model name and its prices. The assistant tries the steps from top to bottom.
3. Open the chat in the customer panel and ask a question.
4. The question appears in **AI turns** with its model and cost.

Until the chain has a step, the chat pages answer 403 and the chat button is hidden. This is expected.

## SaaSykit Tenancy

SaaSykit already has both panels and the user contracts, so steps 3 and 4 become:

- `app/Providers/Filament/AdminPanelProvider.php` gets the admin plugin with `authorize: fn (): bool => (bool) auth()->user()?->isAdmin()`.
- `app/Providers/Filament/DashboardPanelProvider.php` gets the customer plugin. Keep its `->tenant(Tenant::class, 'uuid')`; the MCP address then carries the workspace's uuid.
- Check tool abilities with SaaSykit's own permissions:

```php
use App\Services\TenantPermissionService;
use Filament\Facades\Filament;

->authorizeUsing(fn (string $ability): bool => Filament::getTenant() !== null
    && app(TenantPermissionService::class)->tenantUserHasPermissionTo(Filament::getTenant(), auth()->user(), $ability))
```

- The dashboard theme already exists: add the `@source` line to `resources/css/filament/dashboard/theme.css`.

This section follows SaaSykit's code; the steps above it were run on a clean Laravel 13 with Filament 5.
