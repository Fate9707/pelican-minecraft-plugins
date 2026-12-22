<div class="flex flex-wrap items-end gap-3">
    @if ($activeTab === 'installed')
        <label class="flex flex-col gap-1 text-sm font-medium">
            {{ trans('pelican-minecraft-plugins::strings.page.source') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="installedSource">
                    <option value="">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                    <option value="modrinth">Modrinth</option>
                    <option value="hangar">Hangar</option>
                    <option value="spigot">Spigot</option>
                    <option value="unknown">{{ trans('pelican-minecraft-plugins::strings.page.unknown') }}</option>
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        @if (!$updatesOnly)
            <label class="flex flex-col gap-1 text-sm font-medium">
                {{ trans('pelican-minecraft-plugins::strings.filters.status') }}
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="installedStatus">
                        <option value="">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                        <option value="update">{{ trans('pelican-minecraft-plugins::strings.filters.has_update') }}</option>
                        <option value="no_update">{{ trans('pelican-minecraft-plugins::strings.filters.no_update') }}</option>
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @endif
    @else
        @if ($source === 'modrinth' && count($pluginCategories) > 0)
            <label class="flex flex-col gap-1 text-sm font-medium">
                {{ trans('pelican-minecraft-plugins::strings.filters.category') }}
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="pluginCategory">
                        <option value="">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                        @foreach ($pluginCategories as $category)
                            <option value="{{ $category }}">{{ str($category)->replace('-', ' ')->title() }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @elseif ($source !== 'modrinth' && count($providerCategories) > 0)
            <label class="flex flex-col gap-1 text-sm font-medium">
                {{ trans('pelican-minecraft-plugins::strings.filters.category') }}
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="providerCategory">
                        <option value="">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                        @foreach ($providerCategories as $id => $name)
                            <option value="{{ $id }}">{{ $name }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @endif
        @if (!$loader?->isProxy())
        <label class="flex flex-col gap-1 text-sm font-medium">
            {{ trans('pelican-minecraft-plugins::strings.page.version') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="pluginFilters.gameVersion">
                    <option value="server">{{ trans('pelican-minecraft-plugins::strings.filters.server_version') }}</option>
                    <option value="all">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                    @foreach ($gameVersions as $version)
                        <option value="{{ $version }}">{{ $version }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        @endif
        @if ($loader?->isProxy())
            <label class="flex flex-col gap-1 text-sm font-medium">
                {{ trans('pelican-minecraft-plugins::strings.filters.proxy_version') }}
                <x-filament::input.wrapper>
                    <x-filament::input.select wire:model.live="proxyVersionOverride">
                        <option value="">
                            {{ trans('pelican-minecraft-plugins::strings.filters.server_version') }}
                            · {{ $proxyDetectedVersion ?: trans('pelican-minecraft-plugins::strings.page.unknown') }}
                        </option>
                        @if ($proxyVersionOverride !== '' && !in_array($proxyVersionOverride, $proxyVersions, true))
                            <option value="{{ $proxyVersionOverride }}">{{ $proxyVersionOverride }}</option>
                        @endif
                        @foreach ($proxyVersions as $version)
                            <option value="{{ $version }}">{{ $version }}</option>
                        @endforeach
                    </x-filament::input.select>
                </x-filament::input.wrapper>
            </label>
        @endif
        <label class="flex flex-col gap-1 text-sm font-medium">
            {{ trans('pelican-minecraft-plugins::strings.filters.updatedDays') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="pluginFilters.updatedDays">
                    <option value="">{{ trans('pelican-minecraft-plugins::strings.page.view_all') }}</option>
                    @foreach (['30', '90', '365'] as $days)
                        <option value="{{ $days }}">{{ trans('pelican-minecraft-plugins::strings.filters.days', ['count' => $days]) }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <label class="flex flex-col gap-1 text-sm font-medium">
            {{ trans('pelican-minecraft-plugins::strings.filters.sort') }}
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="pluginSort">
                    @foreach ($source === 'modrinth' ? ['relevance', 'downloads', 'updated', 'newest'] : ['downloads', 'updated', 'newest'] as $sort)
                        <option value="{{ $sort }}">{{ trans('pelican-minecraft-plugins::strings.filters.'.$sort) }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
    @endif
    <button type="button" wire:click="resetPluginFilters" class="text-sm font-medium underline">
        {{ trans('pelican-minecraft-plugins::strings.filters.reset') }}
    </button>
</div>
