<?php

namespace Packstub\FilamentAgents\Resources\AgentProviders\Pages;

use Filament\Resources\Pages\ManageRecords;
use Illuminate\Contracts\Support\Htmlable;
use Packstub\FilamentAgents\Resources\AgentProviders\AgentProviderResource;

class ManageAgentProviders extends ManageRecords
{
    protected static string $resource = AgentProviderResource::class;

    /** Filament title-cases the plural label; keep the sidebar's sentence case everywhere. */
    public function getTitle(): string|Htmlable
    {
        return __('AI providers');
    }

    protected function getHeaderActions(): array
    {
        return [AgentProviderResource::createAction()];
    }
}
