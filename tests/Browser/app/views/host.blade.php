<div>
    <output id="count">{{ $count }}</output>
    <button id="increment" wire:click="increment">Increment</button>
    <button id="insert-search" wire:click="insertSearch">Insert search</button>
    <button id="open-from-php" wire:click="openSearch">Open from PHP</button>
    @if ($withSearch)
        <livewire:global-search key="late" />
    @endif
</div>
