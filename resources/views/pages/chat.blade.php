<x-filament-panels::page>
    {{-- The chat itself is the engine's (packstub-agents-chat::chat): an Alpine component over plain HTTP that keeps
         itself up to date, so this page never re-renders it (wire:ignore). Its notices become Filament notifications. --}}
    <div
        wire:ignore
        x-data
        x-on:agents-notify.window="
            const notice = $event.detail
            const notification = new FilamentNotification().title(notice.title)
            if (notice.body) notification.body(notice.body)
            if (notice.persistent) notification.persistent()
            notification.status(notice.level ?? 'info').send()
        "
        @if ($embedded)
            {{-- The slide-over's frame holds the chat and nothing else: any other address opens in the window around it.
                 Two listeners, because wire:navigate and Alpine.navigate never reach the browser as a followed link. --}}
            x-init="
                const leaves = (url) => ! new URL(url, window.location.href).searchParams.has('embedded')
                document.addEventListener('livewire:navigate', (event) => {
                    if (! leaves(event.detail.url)) return
                    event.preventDefault()
                    window.top.location.assign(event.detail.url)
                })
                document.addEventListener('click', (event) => {
                    const link = event.target.closest?.('a[href]')
                    if (! link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
                    if (link.target || link.hasAttribute('download') || link.getAttribute('href').startsWith('#')) return
                    if (! ['http:', 'https:'].includes(link.protocol) || ! leaves(link.href)) return
                    event.preventDefault()
                    window.top.location.assign(link.href)
                })
            "
        @endif
    >
        {!! $this->chatHtml() !!}
    </div>
</x-filament-panels::page>
