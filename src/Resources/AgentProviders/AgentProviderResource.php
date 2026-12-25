<?php

namespace Packstub\FilamentAgents\Resources\AgentProviders;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Packstub\Agents\Models\AgentProvider;
use Packstub\Agents\Support\AgentTokens;
use Packstub\Agents\Support\ProviderPolicy;
use Packstub\FilamentAgents\AgentsPlugin;
use Packstub\FilamentAgents\Forms\ToolPicker;
use Packstub\FilamentAgents\Resources\AgentProviders\Pages\ManageAgentProviders;

/**
 * AI providers (the operator panel): the catalog of vendors the assistant may call. The full key never leaves the
 * server: the table shows the mask, the edit form has no key field, and "Change key" opens an empty field.
 */
class AgentProviderResource extends Resource
{
    protected static ?string $model = AgentProvider::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?int $navigationSort = 21;

    public static function getNavigationGroup(): ?string
    {
        return __('AI');
    }

    public static function getNavigationLabel(): string
    {
        return __('AI providers');
    }

    public static function getModelLabel(): string
    {
        return __('AI provider');
    }

    public static function getPluralModelLabel(): string
    {
        return __('AI providers');
    }

    public static function canViewAny(): bool
    {
        return AgentsPlugin::current()?->canManageCatalog() ?? false;
    }

    public static function canCreate(): bool
    {
        return self::canViewAny();
    }

    public static function canEdit(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function canDelete(Model $record): bool
    {
        return self::canViewAny();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::fields());
    }

    /** @return array<int, Component> */
    private static function fields(bool $withDriver = false, bool $withKey = false): array
    {
        // On edit the driver is no field: it comes from the record.
        $driver = function (Get $get, ?AgentProvider $record): string {
            $value = $get('driver') ?? $record?->driver;

            return is_string($value) ? $value : '';
        };
        $needsUrl = fn (Get $get, ?AgentProvider $record): bool => in_array($driver($get, $record), AgentProvider::NEEDS_URL, true);
        $isBedrock = fn (Get $get, ?AgentProvider $record): bool => $driver($get, $record) === 'bedrock';
        $supported = fn (Get $get, ?AgentProvider $record): array => self::supportedAbilities($driver($get, $record));

        $chat = fn (Get $get): bool => in_array('chat', (array) $get('abilities'), true);

        return [
            ...($withDriver ? [Select::make('driver')
                ->label(__('Type'))
                ->options(array_combine(AgentProvider::drivers(), AgentProvider::drivers()))
                ->required()
                ->live()
                ->afterStateUpdated(fn (Set $set, ?string $state) => $set('abilities', self::supportedAbilities((string) $state)))] : []),
            TextInput::make('name')->label(__('Provider'))->required()->maxLength(100),
            TextInput::make('url')->label(__('URL'))->url()->maxLength(255)
                ->visible($needsUrl)
                ->required($needsUrl),
            TextInput::make('region')->label(__('AWS region'))->placeholder('us-east-1')->maxLength(50)
                ->regex('/^[a-z]{2}(-[a-z]+)+-\d$/')
                ->visible($isBedrock)
                ->required($isBedrock),
            ...($withKey ? [TextInput::make('key')->label(__('Key'))->password()->revealable()->maxLength(500)] : []),
            CheckboxList::make('abilities')->label(__('Allowed to'))
                ->live()
                ->options(fn (Get $get, ?AgentProvider $record): array => array_intersect_key(self::abilityLabels(), array_flip($supported($get, $record))))
                ->in(AgentProvider::ABILITIES)
                ->default(AgentProvider::ABILITIES)
                ->afterStateHydrated(function (CheckboxList $component, Get $get, ?AgentProvider $record) use ($supported): void {
                    if ($record !== null) {
                        $component->state(array_values(array_intersect($record->abilities ?? AgentProvider::ABILITIES, $supported($get, $record))));
                    }
                })
                // What the driver cannot do is never stored.
                ->dehydrateStateUsing(fn (?array $state, Get $get, ?AgentProvider $record): array => array_values(array_filter(
                    $state ?? [],
                    fn ($ability): bool => in_array($ability, $supported($get, $record), true),
                )))
                ->helperText(__('A provider does only what is ticked here.')),
            Toggle::make('no_actions')->label(__('No actions'))
                ->live()
                ->saved(false)
                ->visible($chat)
                ->afterStateHydrated(fn (Toggle $component, ?AgentProvider $record) => $component->state($record?->tools === [])),
            // A hidden picker still saves: no_actions gives [], nothing ticked gives null (every action), unticked Chat keeps the stored value.
            ToolPicker::make('tools')->label(__('Only these actions'))
                ->helperText(__('Leave empty to allow every action the role allows.'))
                ->tools(fn (): array => AgentTokens::availableTools(true))
                ->visible(fn (Get $get): bool => $chat($get) && ! $get('no_actions'))
                ->dehydratedWhenHidden()
                ->dehydrateStateUsing(function ($state, Get $get, ?AgentProvider $record) use ($chat): ?array {
                    if (! $chat($get)) {
                        return $record?->tools;
                    }
                    if ($get('no_actions')) {
                        return [];
                    }
                    $names = array_values(array_filter((array) $state, 'is_string'));

                    return $names === [] ? null : $names;
                }),
            Toggle::make('enabled')->label(__('On'))->default(true),
        ];
    }

    /** @return list<string> */
    private static function supportedAbilities(string $driver): array
    {
        if ($driver === '') {
            return [];
        }

        return array_values(array_filter(AgentProvider::ABILITIES, fn (string $ability): bool => AgentProvider::supports($driver, $ability)));
    }

    /** @return array<string, string> */
    private static function abilityLabels(): array
    {
        return ['chat' => __('Chat'), 'dictation' => __('Dictation'), AgentProvider::SITE_TEXT => __('Site texts'), AgentProvider::SITE_STT => __('Site speech recognition')];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label(__('Provider'))->searchable(),
                TextColumn::make('driver')->label(__('Type'))->badge(),
                TextColumn::make('region_label')->label(__('Processed in'))->color('gray')
                    ->state(fn (AgentProvider $record): string => ProviderPolicy::regionLabel($record->driver, $record->url)),
                TextColumn::make('allowed')->label(__('Allowed to'))->badge()->placeholder(__('Nothing'))
                    ->state(fn (AgentProvider $record): array => array_values(array_intersect_key(
                        self::abilityLabels(),
                        array_flip(array_filter(AgentProvider::ABILITIES, $record->allows(...))),
                    ))),
                TextColumn::make('tools_summary')->label(__('Actions'))
                    ->state(fn (AgentProvider $record): string => match (true) {
                        $record->tools === null => __('All actions'),
                        $record->tools === [] => __('No actions'),
                        default => (string) count($record->tools),
                    }),
                IconColumn::make('paid_note')->label(__('Paid key'))
                    ->state(fn (AgentProvider $record): ?bool => $record->driver === 'gemini' && ! ProviderPolicy::googleKeyPaid($record->key) ? true : null)
                    ->icon(Heroicon::OutlinedExclamationTriangle)
                    ->color('warning')
                    ->tooltip(fn (AgentProvider $record): ?string => $record->driver === 'gemini' ? (string) __('Free Google keys may be used for training. Confirm the key is paid.') : null),
                TextColumn::make('url')->label(__('URL'))->placeholder('—')->toggleable(),
                TextColumn::make('masked_key')->label(__('Key'))
                    ->state(fn (AgentProvider $record): string => $record->maskedKey() ?? __('No key')),
                ToggleColumn::make('enabled')->label(__('On')),
            ])
            ->filters([
                SelectFilter::make('driver')->label(__('Type'))->options(array_combine(AgentProvider::drivers(), AgentProvider::drivers())),
                TernaryFilter::make('enabled')->label(__('On')),
            ])
            ->recordActions([
                Action::make('changeKey')
                    ->label(fn (AgentProvider $record): string => $record->maskedKey() !== null ? __('Change key') : __('Enter key'))
                    ->icon(Heroicon::OutlinedKey)
                    ->schema([TextInput::make('key')->label(__('Key'))->password()->revealable()->maxLength(500)])
                    ->action(function (array $data, AgentProvider $record): void {
                        if (filled($data['key'] ?? null)) {
                            $record->update(['key' => $data['key']]);
                        }
                    }),
                Action::make('confirmPaidKey')
                    ->label(__('Confirm paid key'))
                    ->icon(Heroicon::OutlinedCheckBadge)
                    ->visible(fn (AgentProvider $record): bool => $record->driver === 'gemini' && filled($record->key)
                        && $record->paid_key_sha256 !== hash('sha256', $record->key))
                    ->modalDescription(__('The key belongs to a Google Cloud project with an active billing account: the free tier trains on data'))
                    ->schema([Checkbox::make('confirmed')->label(__('I confirm the key is paid'))->accepted()])
                    ->action(fn (AgentProvider $record) => $record->update([
                        'paid_confirmed_at' => now(),
                        'paid_confirmed_by' => auth()->id(),
                        'paid_key_sha256' => hash('sha256', (string) $record->key),
                    ])),
                EditAction::make()->schema(self::fields()),
                DeleteAction::make()->visible(fn (AgentProvider $record): bool => ! $record->models()->exists()),
            ]);
    }

    /** The header "create" action: the only place a key is typed at creation. */
    public static function createAction(): CreateAction
    {
        return CreateAction::make()->label(__('Add provider'))->modalHeading(__('Add provider'))
            ->schema(self::fields(withDriver: true, withKey: true));
    }

    public static function getPages(): array
    {
        return ['index' => ManageAgentProviders::route('/')];
    }
}
