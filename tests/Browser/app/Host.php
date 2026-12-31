<?php

namespace PuzzleSoft\GlobalSearch\Tests\Browser\app;

use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Another Livewire component on the page. It can insert the search later and open it from PHP. */
class Host extends Component
{
    public int $count = 0;

    public bool $withSearch = false;

    public function increment(): void
    {
        $this->count++;
    }

    public function insertSearch(): void
    {
        $this->withSearch = true;
    }

    public function openSearch(): void
    {
        $this->dispatch('global-search-open');
    }

    public function render(): View
    {
        return view('app::host');
    }
}
