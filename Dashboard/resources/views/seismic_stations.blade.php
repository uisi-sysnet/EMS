@include('layouts.header')
@include('layouts.topbar')

<style>
    .thin-scrollbar::-webkit-scrollbar { width: 5px; height: 5px; }
    .thin-scrollbar::-webkit-scrollbar-track { background: #1A1A1A; border-radius: 10px; }
    .thin-scrollbar::-webkit-scrollbar-thumb { background: #4B5563; border-radius: 10px; }
    .thin-scrollbar::-webkit-scrollbar-thumb:hover { background: #6B7280; }
    .thin-scrollbar { scrollbar-width: thin; scrollbar-color: #4B5563 #1A1A1A; }
</style>

<div id="main-content" class="pt-20 pb-6 px-4 sm:px-6 max-w-8xl mx-auto w-full overflow-hidden flex flex-col h-[calc(100dvh)] max-h-[calc(100dvh)]">
    <div class="bg-surface-900 rounded-2xl shadow-xl border border-border-800 overflow-hidden flex-1 flex flex-col min-h-0">

        <!-- Header -->
        <div class="px-4 sm:px-6 py-3.5 sm:py-4 border-b border-border-800 bg-surface-800 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-1">
            <h2 class="text-lg sm:text-xl font-semibold text-text-100 flex items-center gap-2.5">
                <span class="leading-tight uppercase tracking-wide">Manage Seismic Stations</span>
            </h2>
            <span class="text-xs sm:text-sm text-text-400">Create and manage your seismic monitoring stations</span>
        </div>

        <!-- Content -->
        <div class="flex-1 overflow-y-auto thin-scrollbar min-h-0 bg-background-900 py-6 px-5 sm:px-8">

            @if(session('success'))
                <div class="mb-6 px-4 py-3 rounded-lg border border-munti-green-600/30 bg-munti-green-700/15 text-munti-green-400 text-sm font-medium">
                    {{ session('success') }}
                </div>
            @endif

            <!-- Readings dated in the future (wrong station clock), shown only when there are any -->
            <div id="future-panel" class="hidden mb-6 rounded-xl border border-munti-yellow-500/30 bg-munti-yellow-600/10 p-4 sm:p-5">
                <h3 class="text-sm font-bold text-munti-yellow-400 uppercase tracking-wider mb-1">Readings dated in the future</h3>
                <p class="text-xs text-text-300 mb-3">These stations sent readings with a wrong clock. They make a station look online until that date and show the wrong latest time. New ones are no longer stored; delete these to correct the dashboard, then fix the station's clock.</p>
                <div class="overflow-x-auto thin-scrollbar">
                    <table class="min-w-full text-xs">
                        <thead class="text-text-500 uppercase tracking-wider text-[11px]">
                            <tr><th class="text-left py-1.5 pr-4 font-medium">Station</th><th class="text-right py-1.5 pr-4 font-medium">Readings</th><th class="text-left py-1.5 pr-4 font-medium">Earliest date</th><th class="text-left py-1.5 font-medium">Latest date</th></tr>
                        </thead>
                        <tbody id="future-rows" class="text-text-200"></tbody>
                    </table>
                </div>
                <div class="mt-3 flex flex-wrap items-center gap-3">
                    <button type="button" id="future-delete" class="hidden px-3.5 py-2 text-xs font-semibold rounded-lg bg-munti-red-600 hover:bg-munti-red-500 text-white transition disabled:opacity-50"></button>
                    <span id="future-msg" class="text-xs text-text-300" role="status"></span>
                </div>
            </div>

            <div class="bg-surface-800 rounded-xl border border-border-700 overflow-hidden flex flex-col shadow-sm">

                <!-- Form Section -->
                <div class="p-5 border-b border-border-700">
                    <h3 class="text-sm font-bold text-text-100 uppercase tracking-wider mb-4 flex items-center gap-2">
                        <span class="w-1.5 h-1.5 rounded-full bg-radar-400"></span>
                        Add New Seismic Station
                    </h3>

                    <form action="{{ route('seismic-stations.store') }}" method="POST">
                        @csrf

                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">
                            <!-- Station ID -->
                            <div class="flex flex-col">
                                <label for="station_id" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Station ID <span class="text-munti-red-400">*</span>
                                </label>
                                <input type="text" id="station_id" name="station_id" value="{{ old('station_id') }}" required
                                    class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition @error('station_id') border-munti-red-500 @enderror">
                                @error('station_id')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Station Name -->
                            <div class="flex flex-col">
                                <label for="station_name" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Station Name
                                </label>
                                <input type="text" id="station_name" name="station_name" value="{{ old('station_name') }}"
                                    class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition @error('station_name') border-munti-red-500 @enderror">
                                @error('station_name')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Latitude -->
                            <div class="flex flex-col">
                                <label for="latitude" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Latitude
                                </label>
                                <input type="number" step="any" id="latitude" name="latitude" value="{{ old('latitude') }}"
                                    class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition @error('latitude') border-munti-red-500 @enderror">
                                @error('latitude')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Longitude -->
                            <div class="flex flex-col">
                                <label for="longitude" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Longitude
                                </label>
                                <input type="number" step="any" id="longitude" name="longitude" value="{{ old('longitude') }}"
                                    class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition @error('longitude') border-munti-red-500 @enderror">
                                @error('longitude')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Elevation -->
                            <div class="flex flex-col">
                                <label for="elevation_m" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Elevation (m)
                                </label>
                                <input type="number" step="any" id="elevation_m" name="elevation_m" value="{{ old('elevation_m') }}"
                                    class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition @error('elevation_m') border-munti-red-500 @enderror">
                                @error('elevation_m')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>

                            <!-- Combined: Enabled + Create Station Button -->
                            <div class="flex flex-col justify-end">
                                <label class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                    Enabled
                                </label>
                                <div class="flex items-center gap-3 flex-1">
                                    <div class="flex items-center h-11 px-3.5">
                                        <input type="hidden" name="enabled" value="0">
                                        <input type="checkbox" id="enabled" name="enabled" value="1"
                                            {{ old('enabled', true) ? 'checked' : '' }}
                                            class="h-4 w-4 rounded border-border-600 bg-surface-900 text-munti-green-600 focus:ring-munti-green-500 focus:ring-offset-0">
                                    </div>

                                    <button type="submit"
                                            class="flex-1 px-6 py-2.5 h-11 bg-munti-green-600 hover:bg-munti-green-500 text-text-100 font-semibold rounded-lg transition border border-munti-green-500/30 flex items-center justify-center gap-2 whitespace-nowrap">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                                        </svg>
                                        Create Station
                                    </button>
                                </div>
                                @error('enabled')
                                    <p class="mt-1 text-xs text-munti-red-400">{{ $message }}</p>
                                @enderror
                            </div>
                        </div>
                    </form>
                </div>

                <!-- Edit Station Modal -->
                <div id="editModal" class="fixed inset-0 bg-black/70 backdrop-blur-sm z-50 hidden items-center justify-center p-4" style="display: none;">
                    <div class="bg-surface-800 rounded-2xl border border-border-700 shadow-2xl w-full max-w-4xl max-h-[90vh] overflow-y-auto thin-scrollbar">
                        <div class="sticky top-0 bg-surface-800/95 backdrop-blur-sm px-6 py-4 border-b border-border-700 flex items-center justify-between">
                            <h3 class="text-lg font-semibold text-text-100 flex items-center gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5 text-radar-400" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                </svg>
                                Edit Seismic Station
                            </h3>
                            <button type="button" onclick="closeEditModal()" class="p-2 rounded-lg hover:bg-surface-700 text-text-400 hover:text-text-100 transition">
                                <svg xmlns="http://www.w3.org/2000/svg" class="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                                </svg>
                            </button>
                        </div>

                        <form id="editForm" method="POST" class="p-6">
                            @csrf
                            @method('PUT')

                            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                                <!-- Station ID -->
                                <div class="flex flex-col">
                                    <label for="edit_station_id" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Station ID <span class="text-munti-red-400">*</span>
                                    </label>
                                    <input type="text" id="edit_station_id" name="station_id" required
                                        class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition">
                                </div>

                                <!-- Station Name -->
                                <div class="flex flex-col">
                                    <label for="edit_station_name" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Station Name
                                    </label>
                                    <input type="text" id="edit_station_name" name="station_name"
                                        class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition">
                                </div>

                                <!-- Enabled -->
                                <div class="flex flex-col">
                                    <label class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Enabled
                                    </label>
                                    <div class="flex items-center h-11 px-3.5">
                                        <input type="hidden" name="enabled" value="0">
                                        <input type="checkbox" id="edit_enabled" name="enabled" value="1"
                                            class="h-4 w-4 rounded border-border-600 bg-surface-900 text-munti-green-600 focus:ring-munti-green-500 focus:ring-offset-0">
                                        <label for="edit_enabled" class="ml-2 text-sm text-text-300">Enable this station</label>
                                    </div>
                                </div>

                                <!-- Latitude -->
                                <div class="flex flex-col">
                                    <label for="edit_latitude" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Latitude
                                    </label>
                                    <input type="number" step="any" id="edit_latitude" name="latitude"
                                        class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition">
                                </div>

                                <!-- Longitude -->
                                <div class="flex flex-col">
                                    <label for="edit_longitude" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Longitude
                                    </label>
                                    <input type="number" step="any" id="edit_longitude" name="longitude"
                                        class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition">
                                </div>

                                <!-- Elevation -->
                                <div class="flex flex-col">
                                    <label for="edit_elevation_m" class="block text-xs font-medium text-text-400 mb-1.5 uppercase tracking-wide">
                                        Elevation (m)
                                    </label>
                                    <input type="number" step="any" id="edit_elevation_m" name="elevation_m"
                                        class="w-full px-3.5 py-2.5 border border-border-600 rounded-lg bg-surface-900 text-text-100 placeholder-text-500 focus:ring-2 focus:ring-radar-500/40 focus:border-radar-500 text-sm transition">
                                </div>
                            </div>

                            <div class="mt-6 pt-4 border-t border-border-700 flex justify-end gap-3">
                                <button type="button" onclick="closeEditModal()"
                                        class="px-4 py-2.5 text-sm font-medium text-text-300 hover:text-text-100 bg-surface-700 hover:bg-surface-600 rounded-lg transition border border-border-600">
                                    Cancel
                                </button>
                                <button type="submit"
                                        class="px-6 py-2.5 bg-radar-500 hover:bg-radar-400 text-text-100 font-semibold rounded-lg transition border border-radar-400/30 flex items-center gap-2">
                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                                    </svg>
                                    Update Station
                                </button>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Table Section -->
                <div class="flex-1 flex flex-col min-h-0">
                    <div class="px-5 py-3 border-b border-border-700 bg-surface-900/40 flex items-center justify-between">
                        <h4 class="text-xs font-semibold text-text-400 uppercase tracking-wider flex items-center gap-2">
                            <span class="w-1.5 h-1.5 rounded-full bg-munti-green-400"></span>
                            Existing Seismic Stations
                        </h4>
                        <span class="text-xs text-text-500">{{ $stations->count() }} station(s)</span>
                    </div>

                    <div class="overflow-x-auto thin-scrollbar flex-1">
                        @if($stations->count())
                            <table class="min-w-full divide-y divide-border-700">
                                <thead class="bg-surface-900/60 text-[11px] uppercase tracking-wider text-text-500 sticky top-0 z-10">
                                    <tr>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Station ID</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Name</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Enabled</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Maintenance</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Latitude</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Longitude</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Elevation (m)</th>
                                        <th scope="col" class="px-4 py-3 text-left font-medium">Updated At</th>
                                        <th scope="col" class="px-4 py-3 text-center font-medium">Actions</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-border-800">
                                    @foreach($stations as $station)
                                        <tr class="hover:bg-surface-700/50 transition" data-station-id="{{ $station->station_id }}">
                                            <td class="px-4 py-2.5 whitespace-nowrap font-mono text-xs text-munti-green-400">
                                                {{ $station->station_id }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-text-200">
                                                {{ $station->station_name ?? '-' }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium border
                                                    {{ $station->enabled
                                                        ? 'bg-munti-green-700/15 text-munti-green-400 border-munti-green-600/30'
                                                        : 'bg-munti-red-700/15 text-munti-red-400 border-munti-red-600/30' }}">
                                                    {{ $station->enabled ? 'Yes' : 'No' }}
                                                </span>
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap">
                                                @include('partials.maintenance-toggle', ['url' => route('seismic-stations.maintenance', $station->station_id), 'on' => $station->maintenance])
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-text-300">
                                                {{ $station->latitude ?? '-' }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-text-300">
                                                {{ $station->longitude ?? '-' }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-text-300">
                                                {{ $station->elevation_m ?? '-' }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-xs text-text-500">
                                                {{ $station->updated_at ? $station->updated_at->format('Y-m-d H:i') : '-' }}
                                            </td>
                                            <td class="px-4 py-2.5 whitespace-nowrap text-center">
                                                <div class="flex items-center justify-center gap-1.5">
                                                    <!-- Edit Button -->
                                                    <button type="button"
                                                            onclick="editStation('{{ $station->station_id }}')"
                                                            class="p-1.5 rounded-lg text-text-400 hover:text-radar-400 hover:bg-surface-700/70 transition-all duration-200 group"
                                                            title="Edit Station">
                                                        <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                                                        </svg>
                                                    </button>

                                                    <!-- Delete Button -->
                                                    <button type="button"
                                                            onclick="deleteStation('{{ $station->station_id }}', '{{ $station->station_id }}')"
                                                            class="p-1.5 rounded-lg text-text-400 hover:text-munti-red-400 hover:bg-surface-700/70 transition-all duration-200 group"
                                                            title="Delete Station">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="1.2em" height="1.2em" viewBox="0 0 24 24" class="text-red-400">
                                                            <path fill="currentColor" d="M6 19c0 1.1.9 2 2 2h8c1.1 0 2-.9 2-2V7H6v12zM19 4h-3.5l-1-1h-5l-1 1H5v2h14V4z"/>
                                                        </svg>
                                                    </button>
                                                </div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        @else
                            <div class="flex items-center justify-center h-32 text-sm text-text-500">
                                No stations found.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<script>
// Edit Station
function editStation(stationId) {
    const modal = document.getElementById('editModal');
    modal.style.display = 'flex';

    // Fetch station data
    fetch(`/seismic-stations/${stationId}/edit`)
        .then(response => {
            if (!response.ok) {
                throw new Error('Network response was not ok');
            }
            return response.json();
        })
        .then(data => {
            document.getElementById('edit_station_id').value = data.station_id || '';
            document.getElementById('edit_station_name').value = data.station_name || '';
            document.getElementById('edit_latitude').value = data.latitude || '';
            document.getElementById('edit_longitude').value = data.longitude || '';
            document.getElementById('edit_elevation_m').value = data.elevation_m || '';
            document.getElementById('edit_enabled').checked = data.enabled === true;

            // Set form action
            document.getElementById('editForm').action = `/seismic-stations/${stationId}`;
        })
        .catch(error => {
            console.error('Error:', error);
            alert('Failed to load station data. Please refresh and try again.');
        });
}

function closeEditModal() {
    document.getElementById('editModal').style.display = 'none';
}

// Delete Station
function deleteStation(stationId, stationName) {
    Swal.fire({
        title: 'Delete Station?',
        html: `Are you sure you want to delete station <strong>"${stationName}"</strong>?<br><span style="color: #ef4444;">This action cannot be undone!</span>`,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonColor: '#dc2626',
        cancelButtonColor: '#6b7280',
        confirmButtonText: 'Yes, delete it!',
        cancelButtonText: 'Cancel',
        background: '#1f2937',
        color: '#f3f4f6',
        iconColor: '#f59e0b'
    }).then((result) => {
        if (result.isConfirmed) {
            const form = document.createElement('form');
            form.method = 'POST';
            form.action = `/seismic-stations/${stationId}`;

            const csrfToken = document.createElement('input');
            csrfToken.type = 'hidden';
            csrfToken.name = '_token';
            csrfToken.value = '{{ csrf_token() }}';
            form.appendChild(csrfToken);

            const methodField = document.createElement('input');
            methodField.type = 'hidden';
            methodField.name = '_method';
            methodField.value = 'DELETE';
            form.appendChild(methodField);

            document.body.appendChild(form);
            form.submit();
        }
    });
}

// Readings dated in the future: list them, and let a super admin delete them.
(() => {
    const url = '{{ route('seismic-stations.future') }}';
    const panel = document.getElementById('future-panel');
    const rows = document.getElementById('future-rows');
    const btn = document.getElementById('future-delete');
    const msg = document.getElementById('future-msg');
    const esc = s => { const d = document.createElement('div'); d.textContent = s ?? ''; return d.innerHTML; };
    let total = 0;

    async function load() {
        const res = await fetch(url, { headers: { Accept: 'application/json' } });
        if (!res.ok) return;
        const d = await res.json();
        total = d.stations.reduce((n, s) => n + s.readings, 0);
        panel.classList.toggle('hidden', total === 0);
        rows.innerHTML = d.stations.map(s => `<tr class="border-t border-border-700/60">
            <td class="py-1.5 pr-4 font-mono text-munti-green-400">${esc(s.station_id)}</td>
            <td class="py-1.5 pr-4 text-right tabular-nums">${s.readings.toLocaleString()}</td>
            <td class="py-1.5 pr-4">${esc(s.first)}</td><td class="py-1.5">${esc(s.last)}</td></tr>`).join('');
        btn.classList.toggle('hidden', !d.can_delete);
        btn.textContent = `Delete ${total.toLocaleString()} future-dated reading${total === 1 ? '' : 's'}`;
        if (!d.can_delete) msg.textContent = 'Ask a super admin to delete these.';
    }

    btn.addEventListener('click', () => {
        Swal.fire({
            title: 'Delete future-dated readings?',
            html: `This deletes <strong>${total.toLocaleString()}</strong> seismic reading(s) dated more than 10 minutes in the future.<br><span style="color: #ef4444;">This cannot be undone.</span>`,
            icon: 'warning', showCancelButton: true,
            confirmButtonColor: '#dc2626', cancelButtonColor: '#6b7280',
            confirmButtonText: 'Yes, delete them', cancelButtonText: 'Cancel',
            background: '#1f2937', color: '#f3f4f6', iconColor: '#f59e0b'
        }).then(async result => {
            if (!result.isConfirmed) return;
            btn.disabled = true; msg.textContent = 'Deleting…';
            try {
                const res = await fetch(url, { method: 'DELETE', headers: { Accept: 'application/json',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } });
                const d = await res.json();
                msg.textContent = d.message || (res.ok ? 'Done.' : 'Could not delete the readings.');
                if (res.ok) {
                    await load();
                    if (total === 0) {   // keep the panel up so the result stays visible
                        panel.classList.remove('hidden');
                        btn.classList.add('hidden');
                    }
                }
            } catch (e) {
                msg.textContent = 'Could not delete the readings.';
            } finally {
                btn.disabled = false;
            }
        });
    });

    load();
})();

// Close modal on ESC key
document.addEventListener('keydown', function(event) {
    if (event.key === 'Escape') {
        closeEditModal();
    }
});

// Close modal on backdrop click
document.getElementById('editModal').addEventListener('click', function(event) {
    if (event.target === this) {
        closeEditModal();
    }
});
</script>
@include('layouts.footer')