<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $name }}</title>
</head>
<body>
    <h1>{{ $name }}</h1>
    <input id="outside" aria-label="Outside">
    <button id="open-from-alpine" x-data @click="$dispatch('global-search-open')">Open</button>
    @foreach (['one', 'two', 'without'] as $page)
        <a id="to-{{ $page }}" href="/{{ $page }}" wire:navigate>{{ $page }}</a>
    @endforeach
    @if ($modal)
        <button id="open-modal" data-bs-toggle="modal" data-bs-target="#modal">Modal</button>
        <div class="modal" id="modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><input id="in-modal" aria-label="In modal"></div></div></div>
    @endif
    @if ($host)
        <livewire:host />
    @endif
    @for ($i = 0; $i < $instances; $i++)
        @if ($persist)
            @persist('search') <livewire:global-search /> @endpersist
        @else
            <livewire:global-search />
        @endif
    @endfor
</body>
</html>
