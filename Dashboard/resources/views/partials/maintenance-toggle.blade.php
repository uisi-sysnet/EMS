{{-- Per-station maintenance switch. Needs $url (POST endpoint) and $on (current state). --}}
<label class="inline-flex items-center gap-2 cursor-pointer select-none" title="While on, this station's readings are not saved">
    <input type="checkbox" class="sr-only peer" role="switch" aria-label="Maintenance mode"
           {{ $on ? 'checked' : '' }} onchange="toggleStationMaintenance(this, @js($url))">
    <span class="relative w-9 h-5 rounded-full bg-border-700 transition peer-checked:bg-munti-yellow-500
                 peer-focus-visible:ring-2 peer-focus-visible:ring-munti-yellow-400
                 after:content-[''] after:absolute after:top-0.5 after:left-0.5 after:w-4 after:h-4 after:rounded-full after:bg-white after:transition
                 peer-checked:after:translate-x-4"></span>
    <span class="text-xs text-text-400 peer-checked:text-munti-yellow-400" data-maint-label>{{ $on ? 'On' : 'Off' }}</span>
</label>

@once
<script>
    async function toggleStationMaintenance(input, url) {
        const on = input.checked;
        input.disabled = true;
        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json',
                           'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ maintenance: on }),
            });
            if (!res.ok) throw new Error(`HTTP ${res.status}`);
            input.closest('label').querySelector('[data-maint-label]').textContent = on ? 'On' : 'Off';
        } catch (e) {
            input.checked = !on;
            Swal.fire({ icon: 'error', title: 'Maintenance not changed', text: e.message });
        } finally {
            input.disabled = false;
        }
    }
</script>
@endonce
