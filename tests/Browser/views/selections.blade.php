<main class="main-content">
    <h1>Shared selection acceptance fixture</h1>
    <button type="button" class="button secondary" wire:click="$toggle('locked')">{{ $locked ? 'Unlock selections' : 'Lock selections' }}</button>
    <x-select label="Single choice" wire:model.live="choice" :disabled="$locked">
        <option value="pending">Pending</option><option value="review">Waiting for review</option><option value="done">Done</option>
    </x-select>
    <x-select label="Multiple choices" wire:model.live="choices" multiple :disabled="$locked">
        <option value="pending">Pending</option><option value="review">Waiting for review</option><option value="done">Done</option>
    </x-select>
    <button type="button" class="button primary" wire:click="save">Save choices</button>
    <output id="saved-selection">{{ json_encode(['choice'=>$choice,'choices'=>$choices]) }}</output>
</main>
