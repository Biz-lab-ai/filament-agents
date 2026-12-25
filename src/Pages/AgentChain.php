<?php

namespace Packstub\FilamentAgents\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\DB;
use Packstub\Agents\Models\AgentModel;
use Packstub\Agents\Models\AgentProvider;
use Packstub\FilamentAgents\AgentsPlugin;

/**
 * The chain 1-2-3 of the assistant (the operator panel): the providers and models that answer in the order the
 * form lists them, for chat (picker 'auto') and for voice (picker 'stt'). The fast and deep pickers are not touched.
 * A step whose provider is off for now stays in the saved chain; only a new choice of one is refused.
 *
 * @property Schema $form created by Filament from form() at runtime
 */
class AgentChain extends Page implements HasSchemas
{
    private const array PICKERS = ['text' => 'auto', 'voice' => 'stt'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 22;

    protected static ?string $slug = 'agent-chain';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return AgentsPlugin::current()?->canManageCatalog() ?? false;
    }

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function getNavigationLabel(): string
    {
        return __('Assistant chain');
    }

    public function getTitle(): string|Htmlable
    {
        return __('Assistant chain');
    }

    public function mount(): void
    {
        $state = [];

        foreach (self::PICKERS as $key => $picker) {
            $state[$key] = AgentModel::query()->where('picker', $picker)->orderBy('sort')->orderBy('id')->get()
                ->map(fn (AgentModel $step): array => $step->only([
                    'provider_id', 'model', 'price_input', 'price_output', 'price_cache_read', 'price_cache_write', 'price_per_minute',
                ]))->all();
        }

        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make(__('Chat'))->schema([$this->chain('text', false)]),
                Section::make(__('Voice'))->schema([$this->chain('voice', true)]),
            ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([Action::make('save')->label(__('Save'))->submit('save')->keyBindings(['mod+s'])]),
                ]),
        ]);
    }

    public function save(): void
    {
        abort_unless(static::canAccess(), 403);

        // The native rule with a wildcard: one provider once per chain, checked before the form's own rules.
        $this->validate(
            ['data.text.*.provider_id' => ['distinct'], 'data.voice.*.provider_id' => ['distinct']],
            [],
            ['data.text.*.provider_id' => __('Provider'), 'data.voice.*.provider_id' => __('Provider')],
        );

        $state = $this->form->getState();

        DB::connection(config('packstub-agents.limits_connection'))->transaction(function () use ($state): void {
            foreach (self::PICKERS as $key => $picker) {
                $steps = array_values($state[$key] ?? []);

                foreach ($steps as $index => $step) {
                    AgentModel::query()->updateOrCreate(
                        ['provider_id' => $step['provider_id'], 'picker' => $picker],
                        [
                            'kind' => $key === 'voice' ? 'stt' : 'text',
                            'model' => $step['model'],
                            'price_input' => $step['price_input'] ?? null,
                            'price_output' => $step['price_output'] ?? null,
                            'price_cache_read' => $step['price_cache_read'] ?? null,
                            'price_cache_write' => $step['price_cache_write'] ?? null,
                            'price_per_minute' => $step['price_per_minute'] ?? null,
                            'enabled' => true,
                            'sort' => $index + 1,
                        ],
                    );
                }

                AgentModel::query()->where('picker', $picker)->whereNotIn('provider_id', array_column($steps, 'provider_id'))->delete();
            }
        });

        Notification::make()->title(__('Saved'))->success()->send();
    }

    private function chain(string $key, bool $voice): Repeater
    {
        $picker = self::PICKERS[$key];
        $options = fn (): array => self::options($picker, $voice);
        $price = fn (string $name): TextInput => TextInput::make($name)
            ->required()->numeric()->minValue(0);

        return Repeater::make($key)
            ->hiddenLabel()
            ->maxItems(3)
            ->minItems(0)
            ->reorderable()
            ->addActionLabel(__('Add step'))
            ->itemLabel(fn (string $uuid, Repeater $component): string => __('Step :number', ['number' => array_search($uuid, array_keys($component->getRawState() ?? []), true) + 1]))
            ->schema([
                Select::make('provider_id')->label(__('Provider'))->required()->distinct()->live()
                    ->options($options)
                    ->in(fn (): array => array_keys($options())),
                TextInput::make('model')->label(__('Model'))->required()->maxLength(255)
                    ->datalist(fn ($get): array => AgentModel::query()->where('provider_id', $get('provider_id'))->pluck('model')->unique()->values()->all()),
                ...($voice
                    ? [$price('price_per_minute')->label(__('Price per minute'))->helperText(__('USD per minute'))]
                    : [
                        $price('price_input')->label(__('Input price'))->helperText(__('USD per 1M tokens')),
                        $price('price_output')->label(__('Output price'))->helperText(__('USD per 1M tokens')),
                        $price('price_cache_read')->label(__('Cache read price'))->helperText(__('Put 0 if the model has no cache')),
                        $price('price_cache_write')->label(__('Cache write price'))->helperText(__('Put 0 if the model has no cache')),
                    ]),
            ]);
    }

    /**
     * Ready providers allowed to chat (text) or to dictate (voice), plus those already in this picker's chain (marked when off), read from the
     * database: the form's own state is never trusted for what may be chosen.
     *
     * @return array<int, string>
     */
    private static function options(string $picker, bool $voice): array
    {
        $available = AgentProvider::query()->ready()->orderBy('name')->get()
            ->filter(fn (AgentProvider $provider): bool => $provider->allows($voice ? 'dictation' : 'chat'))
            ->pluck('name', 'id');

        $saved = AgentProvider::query()
            ->whereIn('id', AgentModel::query()->where('picker', $picker)->select('provider_id'))
            ->orderBy('name')->get()
            ->reject(fn (AgentProvider $provider): bool => $available->has($provider->id))
            ->mapWithKeys(fn (AgentProvider $provider): array => [$provider->id => __(':name (unavailable)', ['name' => $provider->name])]);

        return $available->union($saved)->all();
    }
}
