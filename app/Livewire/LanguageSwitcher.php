<?php

namespace App\Livewire;

use App\Services\Workspace;
use Livewire\Attributes\Locked;
use Livewire\Component;

class LanguageSwitcher extends Component
{
    public string $locale = 'en';

    #[Locked]
    public string $returnUrl;

    public function mount(): void
    {
        $this->locale = app()->getLocale();
        $this->returnUrl = request()->getRequestUri();
    }

    public function updatedLocale(): void
    {
        $this->validate(['locale' => 'required|in:en,de']);
        session()->put('locale', $this->locale);
        if (auth()->check()) {
            Workspace::put('locale', $this->locale);
        }
        $current = parse_url(request()->header('Referer', ''));
        $path = $current['path'] ?? '';
        if (in_array($path, ['/dashboard', '/login', '/setup'], true) || str_starts_with($path, '/desk/')) {
            $this->returnUrl = $path.(isset($current['query']) ? '?'.$current['query'] : '');
        }
        $this->redirect($this->returnUrl, navigate: true);
    }

    public function render()
    {
        return view('livewire.language-switcher');
    }
}
