<x-layouts::auth :title="__('Owner login')">
    <div class="flex flex-col gap-6" x-data="{ busy: false, error: '', requestErrors: @js(collect([401,403,404,419,422,429,500,503])->mapWithKeys(fn($status) => [$status => __('errors.request_'.$status)])->all()), async login(form) { this.busy = true; this.error = ''; try { const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' } }); if (!response.ok) { const body = await response.json().catch(() => ({})); this.error = Object.values(body.errors || {}).flat().join(' ') || this.requestErrors[response.status] || this.requestErrors[500]; return; } window.Livewire.navigate(@js(route('dashboard'))); } catch { this.error = this.requestErrors[503]; } finally { this.busy = false; } } }" @desk-request-failed.window="error = requestErrors[$event.detail.status] || requestErrors[500]">
        <x-auth-header :title="__('Welcome to Product Desk')" :description="__('Log in to your local Bildau workspace.')" />
        <x-auth-session-status class="text-center" :status="session('status')" />
        <p class="field-error" role="alert" x-show="error" x-text="error" x-cloak></p>
        <form @submit.prevent="login($el)" method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf
            <flux:input name="email" :label="__('Owner email')" :value="old('email')" type="email" required autofocus autocomplete="email" />
            <flux:input name="password" :label="__('Password')" type="password" required autocomplete="current-password" viewable />
            <flux:checkbox name="remember" :label="__('Remember me on this Mac')" />
            <flux:button variant="primary" type="submit" x-bind:disabled="busy" class="w-full"><span x-show="!busy">{{ __('Log in') }}</span><span x-show="busy" x-cloak>{{ __('Signing in…') }}</span></flux:button>
        </form>
        <p class="text-sm muted">{{ __('Single owner · Local only. Recover access using') }} <code>dashboard:owner --reset-password</code> {{ __('in Sail.') }}</p>
    </div>
</x-layouts::auth>
