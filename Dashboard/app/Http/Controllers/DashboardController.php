<?php

namespace App\Http\Controllers;

use App\Models\SeismicStation;
use App\Models\Station;
use App\Models\WaterLevel;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Process\Process;

class DashboardController extends Controller
{
    // Fixed canvas for the JPEG export (generateImageReport). Unlike the
    // PDF, this can't grow to fit content, so the station tables are
    // capped and a "+N more" note is shown when a list runs past that.
    private const IMAGE_WIDTH          = 1240;
    private const IMAGE_HEIGHT         = 1754;
    private const IMAGE_MARGIN         = 48;
    private const IMAGE_MAX_TABLE_ROWS = 8;
    private const IMAGE_MAX_PORT_ROWS  = 5;

    public function index()
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();
        $systemSummary = $this->buildSystemSummary();
        $cameraCounts = $this->getCameraStatusCounts();
        $leadSensorCounts = $this->getLeadSensorStatusCounts();
        $waterLevelData = $this->buildWaterLevelData();

        $systemHealth = $this->buildSystemHealth();
        return view('index', compact('airQualityData', 'seismicData', 'waterLevelData', 'systemSummary', 'cameraCounts', 'leadSensorCounts', 'systemHealth'));
    }

    /**
     * CityWatch — full-screen satellite map of every located station with
     * live sensor / camera / network status (citywatch.blade.php).
     */
    public function citywatch()
    {
        // Live view and PTZ are admin-only (same as the Live View page), and
        // the MediaMTX read credential is only handed to those roles.
        $canViewCameras = in_array(session('role'), ['admin', 'superAdmin'], true);

        return view('citywatch', [
            'mapStations'      => $this->citywatchSnapshot(),
            'canViewCameras'   => $canViewCameras,
            'mediamtxReadUser' => $canViewCameras ? config('services.mediamtx.read_user') : null,
            'mediamtxReadPass' => $canViewCameras ? config('services.mediamtx.read_pass') : null,
        ]);
    }

    /**
     * JSON polled by CityWatch every 20s, same cadence as the dashboard.
     */
    public function citywatchData()
    {
        return response()->json([
            'mapStations' => $this->citywatchSnapshot(),
            'generatedAt' => now()->timezone('Asia/Manila')->format('Y-m-d h:i A'),
        ]);
    }

    private function citywatchSnapshot(): array
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();
        $waterLevelData = $this->buildWaterLevelData();

        // Same online/idle/offline thresholds as the dashboard (data()).
        $this->annotateStatus($airQualityData, 2, 3);
        $this->annotateStatus($seismicData, 2, 3);
        $this->annotateStatus($waterLevelData, 2, 3);

        return $this->buildMapData($airQualityData, $seismicData, $waterLevelData);
    }

    /**
     * One marker per located station for the dashboard's Station Map, with
     * the status of each component at that site:
     *
     * - sensors: from the station's own readings — online when it has
     *   reported data recently (annotateStatus() thresholds), so the map
     *   always agrees with the station tables.
     * - camera:  the camera whose `location` matches the station name (the
     *   same join drawImgAirQualityStationTable() uses), status per
     *   buildCameraData().
     * - network: ping of the station's lead_ip (buildLeadSensorData(),
     *   cached 15s). Seismic stations report over MQTT/SMS and have no
     *   pingable address, so they have no network entry.
     *
     * Cameras with their own coordinates that aren't matched to any station
     * get a marker of their own. Stations without coordinates are skipped
     * and counted in `unlocated` so the UI can say why they're missing.
     *
     * Water level stations work like air quality ones: sensors from their
     * own readings (IOT_water_level.sensor_data), network from a ping of
     * their lead_ip.
     *
     * Expects all collections to already carry ->status (annotateStatus()).
     */
    private function buildMapData($airQualityData, $seismicData, $waterLevelData = null): array
    {
        $cameras = $this->buildCameraData();
        $camerasByStation = $cameras
            ->filter(fn ($c) => filled($c->location))
            ->groupBy(fn ($c) => mb_strtolower(trim($c->location)));
        $matchedCameraKeys = [];

        $leadSensors = $this->buildLeadSensorData()->keyBy('station_mn');

        $cameraFor = function (string $stationName) use ($camerasByStation, &$matchedCameraKeys) {
            $key = mb_strtolower(trim($stationName));
            $group = $camerasByStation->get($key);
            if (!$group || $group->isEmpty()) {
                return null;
            }
            $matchedCameraKeys[$key] = true;
            $online = $group->where('status', 'online')->count();

            return [
                'name'    => $group->pluck('name')->filter()->implode(', ') ?: 'Camera',
                'count'   => $group->count(),
                'online'  => $online,
                'status'  => $online === $group->count() ? 'online' : ($online > 0 ? 'idle' : 'offline'),
                'cameras' => $group->map(fn ($c) => $this->mapCameraEntry($c))->values()->all(),
            ];
        };

        // online  = every installed component is online
        // offline = nothing at the site is reachable or reporting
        // warning = anything in between (e.g. sensors up, camera down)
        $overall = function (array $components): string {
            $statuses = array_column(array_filter($components), 'status');
            $up = array_intersect($statuses, ['online', 'idle']);

            if (empty($up)) {
                return 'offline';
            }
            return array_unique($statuses) === ['online'] ? 'online' : 'warning';
        };

        $markers   = [];
        $unlocated = 0;

        $aqStations = Station::where(function ($q) {
            $q->where('deleted', false)->orWhereNull('deleted');
        })->get()->keyBy('station_mn');

        foreach ($airQualityData as $item) {
            $station = $aqStations->get($item->station_mn);
            if (!$station) {
                continue;   // soft-deleted
            }
            if ($station->latitude === null || $station->longitude === null) {
                $unlocated++;
                continue;
            }

            $lead = $leadSensors->get($item->station_mn);
            $components = [
                'sensors' => ['status' => $item->status, 'latest_at' => $item->latest_at, 'total' => (int) $item->total],
                'camera'  => $cameraFor($item->station),
                'network' => $lead ? ['status' => $lead->status, 'ip' => $lead->ip] : null,
            ];

            $markers[] = [
                'id'        => 'aq:' . $item->station_mn,
                'type'      => 'aq',
                'name'      => $item->station,
                'code'      => $item->station_mn,
                'location'  => $station->location,
                'lat'       => (float) $station->latitude,
                'lng'       => (float) $station->longitude,
                'status'    => $overall($components),
                'enabled'   => $station->enabled !== false,
            ] + $components;
        }

        $seismicStations = SeismicStation::all()->keyBy('station_id');

        foreach ($seismicData as $item) {
            $station = $seismicStations->get($item->station_id);
            if (!$station || $station->latitude === null || $station->longitude === null) {
                $unlocated++;
                continue;
            }

            $components = [
                'sensors' => ['status' => $item->status, 'latest_at' => $item->latest_at, 'total' => (int) $item->total],
                'camera'  => $cameraFor($item->station),
                'network' => null,
            ];

            $markers[] = [
                'id'        => 'seismic:' . $item->station_id,
                'type'      => 'seismic',
                'name'      => $item->station,
                'code'      => $item->station_id,
                'location'  => null,
                'lat'       => (float) $station->latitude,
                'lng'       => (float) $station->longitude,
                'status'    => $overall($components),
                'enabled'   => $station->enabled !== false,
            ] + $components;
        }

        $waterLevelData = $waterLevelData ?? collect();
        $waterPings = $this->pingHostsCached('dashboard.water_level_ping', collect($waterLevelData)->pluck('ip')->filter()->all());

        foreach ($waterLevelData as $item) {
            if ($item->latitude === null || $item->longitude === null) {
                $unlocated++;
                continue;
            }

            $components = [
                'sensors' => [
                    'status'      => $item->status,
                    'latest_at'   => $item->latest_at,
                    'total'       => (int) $item->total,
                    'water_level' => $item->water_level,
                ],
                'camera'  => $cameraFor($item->station),
                'network' => $item->ip
                    ? ['status' => ($waterPings[$item->ip] ?? false) ? 'online' : 'offline', 'ip' => $item->ip]
                    : null,
            ];

            $markers[] = [
                'id'        => 'water:' . $item->station_mn,
                'type'      => 'water',
                'name'      => $item->station,
                'code'      => $item->station_mn,
                'location'  => $item->location,
                'lat'       => (float) $item->latitude,
                'lng'       => (float) $item->longitude,
                'status'    => $overall($components),
                'enabled'   => $item->enabled,
            ] + $components;
        }

        foreach ($cameras as $i => $camera) {
            $key = mb_strtolower(trim((string) $camera->location));
            if (isset($matchedCameraKeys[$key]) || $camera->latitude === null || $camera->longitude === null) {
                continue;
            }
            $cameraComponent = [
                'name'    => $camera->name ?: 'Camera',
                'count'   => 1,
                'online'  => $camera->status === 'online' ? 1 : 0,
                'status'  => $camera->status,
                'cameras' => [$this->mapCameraEntry($camera)],
            ];

            $markers[] = [
                'id'        => 'camera:' . $i,
                'type'      => 'camera',
                'name'      => $camera->name ?: 'Camera',
                'code'      => null,
                'location'  => $camera->location,
                'lat'       => $camera->latitude,
                'lng'       => $camera->longitude,
                'status'    => $camera->status === 'online' ? 'online' : 'offline',
                'enabled'   => true,
                'sensors'   => null,
                'camera'    => $cameraComponent,
                'network'   => null,
            ];
        }

        return ['markers' => $markers, 'unlocated' => $unlocated];
    }

    /**
     * What CityWatch's camera popup needs to open a live view: the slug
     * addresses both the MediaMTX stream (/cctv-stream/{slug}/whep) and PTZ
     * (/cctv-stream/{slug}/ptz). Disabled cameras aren't published to
     * MediaMTX (same rule as CameraController::live()), so they can't be
     * viewed.
     */
    private function mapCameraEntry(object $camera): array
    {
        return [
            'slug'     => $camera->slug,
            'name'     => $camera->name ?: 'Camera',
            'status'   => $camera->status,
            'ptz'      => $camera->ptz,
            'viewable' => $camera->enabled && filled($camera->slug),
        ];
    }

    /**
     * Snapshot of station statuses and system health for Telegram
     * notifications (daily digest + real-time alerts). Deliberately
     * reuses the exact same helpers as the live dashboard and JSON
     * polling endpoint (buildDashboardData, annotateStatus,
     * buildSystemHealth) so a station or health metric can never read
     * differently in a Telegram message than it does on-screen — the
     * storage-threshold mismatch between the PDF/JPEG reports earlier is
     * exactly the kind of drift this avoids.
     */
    public function telegramSnapshot(): array
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();

        // Same thresholds as data()'s AJAX polling endpoint.
        $idleThresholdMinutes    = 2;
        $offlineThresholdMinutes = 3;

        $airQualityCounts = $this->annotateStatus($airQualityData, $idleThresholdMinutes, $offlineThresholdMinutes);
        $seismicCounts    = $this->annotateStatus($seismicData, $idleThresholdMinutes, $offlineThresholdMinutes);
        $cameraCounts     = $this->getCameraStatusCounts();
        $leadSensorCounts = $this->getLeadSensorStatusCounts();

        $health = $this->buildSystemHealth();

        // buildSystemHealth()'s disk.percent is % USED; storageStatusKey
        // expects % FREE (see its doc comment), so invert here exactly
        // like buildReportContext() does for the PDF/JPEG reports.
        $storagePercentFree = round(100 - $health['disk']['percent'], 1);

        return [
            'airQualityData'   => $airQualityData,   // Collection, each item already has ->status set
            'seismicData'      => $seismicData,
            'airQualityCounts' => $airQualityCounts, // ['online'=>n,'idle'=>n,'offline'=>n]
            'seismicCounts'    => $seismicCounts,
            'cameraCounts'     => $cameraCounts,
            'leadSensorCounts' => $leadSensorCounts,
            'health' => [
                'cpu' => [
                    'percent' => $health['cpu']['percent'],
                    'status'  => $this->usageStatusKey($health['cpu']['percent']),
                ],
                'memory' => [
                    'percent' => $health['memory']['percent'],
                    'status'  => $this->usageStatusKey($health['memory']['percent']),
                ],
                'storage' => [
                    'percent_free' => $storagePercentFree,
                    'status'       => $this->storageStatusKey($storagePercentFree),
                ],
            ],
            'generatedAt' => now()->timezone('Asia/Manila')->format('M j, Y g:i A'),
        ];
    }

    /**
     * Every monitored device with its current status, for the device status
     * tracker (logs:track-device-status), which logs changes to the Logs
     * page. Uses the same builders and thresholds as the dashboard, so a
     * logged "went offline" always matches what the dashboard showed.
     *
     * @return array<int, array{key: string, type: string, name: string, status: string, detail: ?string}>
     */
    public function deviceStatusSnapshot(): array
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();
        $waterLevelData = $this->buildWaterLevelData();
        $this->annotateStatus($airQualityData, 2, 3);
        $this->annotateStatus($seismicData, 2, 3);
        $this->annotateStatus($waterLevelData, 2, 3);

        $devices = [];
        foreach ($airQualityData as $s) {
            $devices[] = ['key' => "aq:{$s->station_mn}", 'type' => 'Air quality station', 'name' => $s->station, 'status' => $s->status, 'detail' => $s->latest_at ? "last data {$s->latest_at}" : 'no data yet'];
        }
        foreach ($seismicData as $s) {
            $devices[] = ['key' => "seismic:{$s->station_id}", 'type' => 'Seismic station', 'name' => $s->station, 'status' => $s->status, 'detail' => $s->latest_at ? "last data {$s->latest_at}" : 'no data yet'];
        }
        foreach ($waterLevelData as $s) {
            if (!$s->enabled) {
                continue;
            }
            $devices[] = ['key' => "water:{$s->station_mn}", 'type' => 'Water level station', 'name' => $s->station, 'status' => $s->status, 'detail' => $s->latest_at ? "last data {$s->latest_at}" : 'no data yet'];
        }
        foreach ($this->buildCameraData() as $camera) {
            if (!$camera->enabled) {
                continue;
            }
            $devices[] = ['key' => "camera:{$camera->id}", 'type' => 'Camera', 'name' => $camera->name ?: "Camera #{$camera->id}", 'status' => $camera->status, 'detail' => trim("{$camera->ip}" . ($camera->location ? " at {$camera->location}" : ''))];
        }
        foreach ($this->buildLeadSensorData() as $lead) {
            $devices[] = ['key' => "lead:{$lead->station_mn}", 'type' => 'Lead sensor', 'name' => $lead->station, 'status' => $lead->status, 'detail' => "ping {$lead->ip}"];
        }

        return $devices;
    }

    /**
     * Per-camera status list:
     * - enabled = false -> Offline
     * - otherwise Online if the camera accepts a connection on its RTSP
     *   port (554, what the live view uses) or its ONVIF port.
     *
     * last_status is deliberately NOT used for this: it's only written when
     * the camera is saved/refreshed/resynced (CameraController::
     * syncOnvifStream()), so one failed sync left a working camera showing
     * Offline indefinitely, and a camera that died later kept showing
     * Online. ICMP ping isn't used either: it's often blocked on camera
     * networks or not permitted for the web server's user, which showed
     * every camera Offline. Results are cached 15s, like the lead sensors.
     *
     * `location` holds the co-located AQ station's station_name (per
     * user) — this is the join key drawImgAirQualityStationTable() uses
     * to match a camera to its station for the Remarks column.
     */
    /**
     * Per-camera status (buildCameraData()), for the Uplink Sentinel report.
     */
    public function cameraStatusList(): \Illuminate\Support\Collection
    {
        return $this->buildCameraData();
    }

    private function buildCameraData(): \Illuminate\Support\Collection
    {
        $cameras = \App\Models\Camera::all();
        $targets = [];
        foreach ($cameras->where('enabled', true) as $camera) {
            if (filled($camera->ip_address)) {
                $targets[$camera->ip_address] = array_unique(array_merge(
                    $targets[$camera->ip_address] ?? [],
                    [554, (int) ($camera->onvif_port ?: 80)]
                ));
            }
        }
        $reachable = $this->remember('dashboard.camera_reachable.' . md5(json_encode($targets)), 15, fn () => $this->tcpReachable($targets));

        return $cameras->map(function ($camera) use ($reachable) {
            if (!$camera->enabled) {
                // Disabled cameras are always offline
                $status = 'offline';
            } else {
                $status = ($reachable[$camera->ip_address] ?? false) ? 'online' : 'offline';
            }

            return (object) [
                'id'        => $camera->id,
                'name'      => $camera->name,
                'slug'      => $camera->slug,
                'ptz'       => $camera->device_type === 'PTZ',
                'enabled'   => (bool) $camera->enabled,
                'location'  => $camera->location,
                'ip'        => $camera->ip_address,
                'status'    => $status,
                // Set when the camera is reachable but its live view couldn't be set up.
                'stream_error' => $camera->last_status === 'error' ? $camera->last_error : null,
                'latitude'  => $camera->latitude !== null ? (float) $camera->latitude : null,
                'longitude' => $camera->longitude !== null ? (float) $camera->longitude : null,
            ];
        })->values();
    }

    private function getCameraStatusCounts(): array
    {
        $counts = ['online' => 0, 'idle' => 0, 'offline' => 0];

        foreach ($this->buildCameraData() as $camera) {
            $counts[$camera->status]++;
        }

        return $counts;
    }

    /**
     * Pings each IP once, in parallel, with a short timeout — used for
     * Lead Sensor status. Unlike Air Quality/Seismic (which report data
     * on their own schedule, so "online" is inferred from a last-seen
     * timestamp) or Camera (which has an explicit last_status column from
     * its own ONVIF sync), Lead Sensor devices have no reporting pipeline
     * of their own, so reachability is checked directly instead.
     *
     * Processes are started together (non-blocking) and only then waited
     * on, so N pings take roughly as long as the slowest one rather than
     * N times a single ping's timeout.
     *
     * @param string[] $ips
     * @return array<string,bool> ip => reachable
     */
    private function pingHosts(array $ips): array
    {
        $ips = array_values(array_unique(array_filter($ips)));
        if (empty($ips)) {
            return [];
        }

        $processes = [];
        foreach ($ips as $ip) {
            // -c 1: send one packet. -W 2: give up after 2s if nothing
            // comes back. Both are GNU ping (iputils-ping) syntax, which
            // is what ships on Debian/Ubuntu — see detectOsVersion().
            $process = new Process(['ping', '-c', '1', '-W', '2', $ip]);
            $process->start();
            $processes[$ip] = $process;
        }

        $results = [];
        foreach ($processes as $ip => $process) {
            $process->wait();
            $results[$ip] = $process->isSuccessful();
        }

        return $results;
    }

    /**
     * Lead Sensor "stations" aren't their own table — each Air Quality
     * station carries the IP of its co-located lead sensor in the
     * `lead_ip` column on the `stations` table (same physical site, same
     * station name; the sensor itself doesn't report data anywhere this
     * app can read). Stations without a lead_ip configured are skipped —
     * they don't have a lead sensor installed.
     *
     * Ping results are cached briefly (15s — a bit under the live
     * dashboard's 20s auto-refresh, see index.blade.php's
     * setInterval(refreshDashboard, 20000)) so the dashboard poll,
     * telegram:check-alerts (every 60s), and report generation landing
     * close together don't each trigger a fresh round of pings.
     */
    private function buildLeadSensorData(): \Illuminate\Support\Collection
    {
        $stations = Station::orderBy('station_mn')
            ->whereNotNull('lead_ip')
            ->where('lead_ip', '!=', '')
            ->get();

        if ($stations->isEmpty()) {
            return collect();
        }

        $pingResults = $this->remember('dashboard.lead_sensor_ping', 15, function () use ($stations) {
            return $this->pingHosts($stations->pluck('lead_ip')->all());
        });

        return $stations
            ->map(function ($station) use ($pingResults) {
                return (object) [
                    'station_mn' => $station->station_mn,
                    'station'    => $station->station_name ?: $station->station_mn,
                    'ip'         => $station->lead_ip,
                    'detail'     => $station->lead_ip,
                    // Ping is a point-in-time reachability check, not a
                    // reporting-timestamp threshold, so there's no natural
                    // "idle" middle state here — just reachable or not.
                    'status'     => ($pingResults[$station->lead_ip] ?? false) ? 'online' : 'offline',
                ];
            })
            ->values();
    }

    private function getLeadSensorStatusCounts(): array
    {
        $counts = ['online' => 0, 'idle' => 0, 'offline' => 0];

        foreach ($this->buildLeadSensorData() as $sensor) {
            $counts[$sensor->status]++;
        }

        return $counts;
    }

    /**
     * JSON endpoint used by the dashboard's AJAX polling (see index.blade.php).
     * Returns everything the view needs to refresh in place: station tables,
     * status counts, and system health tiles — without a full page reload.
     */
    public function data()
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();

        $idleThresholdMinutes    = 2;
        $offlineThresholdMinutes = 3;

        $airQualityCounts = $this->annotateStatus($airQualityData, $idleThresholdMinutes, $offlineThresholdMinutes);
        $seismicCounts    = $this->annotateStatus($seismicData, $idleThresholdMinutes, $offlineThresholdMinutes);
        $cameraCounts     = $this->getCameraStatusCounts();
        $leadSensorCounts = $this->getLeadSensorStatusCounts();

        $waterLevelData   = $this->buildWaterLevelData();
        $waterLevelCounts = $this->annotateStatus($waterLevelData, $idleThresholdMinutes, $offlineThresholdMinutes);

        return response()->json([
            'airQualityData'   => $airQualityData,
            'seismicData'      => $seismicData,
            'waterLevelData'   => $waterLevelData,
            'airQualityCounts' => $airQualityCounts,
            'seismicCounts'    => $seismicCounts,
            'waterLevelCounts' => $waterLevelCounts,
            'cameraCounts'     => $cameraCounts,
            'leadSensorCounts' => $leadSensorCounts,
            'systemHealth'     => $this->buildSystemHealth(),
            'systemSummary'    => $this->buildSystemSummary(),
            'generatedAt'      => now()->timezone('Asia/Manila')->format('Y-m-d h:i A'),
        ]);
    }

    /**
     * Generates a point-in-time PDF snapshot of system status: air quality
     * and seismic station tables (location, status, total readings), plus
     * who generated it and when. Mirrors the same online/idle/offline
     * thresholds used on the live dashboard so the numbers on the PDF match
     * what the user was looking at when they clicked the button.
     */
    public function generateReport(Request $request)
    {
        $ctx = $this->buildReportContext();

        $pdf = Pdf::loadView('reports.system-status', $ctx)->setPaper('a4', 'portrait');

        $filename = 'system-status-report-' . $ctx['generatedAt']->format('Y-m-d_His') . '.pdf';

        return $pdf->download($filename);
    }

    /**
     * Same report as generateReport(), rendered as a flat 1920x1080 JPEG
     * instead of a PDF. Drawn directly with GD rather than a headless
     * browser/Node dependency, so it stays cheap to run on the same
     * low-resource boxes this app already targets (see
     * detectDeviceModel()'s Raspberry Pi device-tree check below). Reuses
     * the DejaVu Sans font dompdf already ships for the PDF report, so no
     * new font files are needed either.
     *
     * Unlike the PDF, the canvas is a fixed size rather than a scrolling
     * page, so the two station tables are capped to
     * IMAGE_MAX_TABLE_ROWS rows each (same total-readings sort
     * buildDashboardData() already applies) with a "+N more" note when a
     * list runs longer than that — see the PDF report for the full list.
     */
    public function generateImageReport(Request $request)
    {
        $ctx    = $this->buildReportContext();
        $pages  = $this->renderSystemStatusPages($ctx);   // returns array of GD resources

        $timestamp = $ctx['generatedAt']->format('Y-m-d_His');

        // Single page → just download the JPEG
        if (count($pages) === 1) {
            $filename = "system-status-report-{$timestamp}.jpg";

            return response()->streamDownload(function () use ($pages) {
                imagejpeg($pages[0], null, 90);
                imagedestroy($pages[0]);
            }, $filename, ['Content-Type' => 'image/jpeg']);
        }

        // Multiple pages → ZIP
        $zipFilename = "system-status-report-{$timestamp}.zip";
        $tmpZip = tempnam(sys_get_temp_dir(), 'report_');

        $zip = new \ZipArchive();
        $zip->open($tmpZip, \ZipArchive::OVERWRITE);

        foreach ($pages as $i => $img) {
            $pageNum = $i + 1;
            ob_start();
            imagejpeg($img, null, 90);
            $jpegData = ob_get_clean();
            imagedestroy($img);

            $zip->addFromString("page-{$pageNum}.jpg", $jpegData);
        }
        $zip->close();

        return response()->download($tmpZip, $zipFilename, [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    /**
     * Same image renderSystemStatusImage() draws for the "Download Image"
     * button, captured as raw JPEG bytes instead of streamed to the
     * browser. Used by the Telegram digest so what gets posted to chat is
     * the same report a user gets from that button — not a separate
     * text-only re-implementation that could drift from it.
     */
    public function buildReportImageJpeg(): string
    {
        $ctx   = $this->buildReportContext();
        $pages = $this->renderSystemStatusPages($ctx);

        // A Telegram photo can only be a single image — same constraint
        // generateImageReport() handles by falling back to a ZIP when
        // there's more than one page. The digest has no ZIP fallback, so
        // it only ever sends page 1; any extra pages (station tables ran
        // past IMAGE_MAX_TABLE_ROWS) are destroyed here instead of leaked.
        // The full multi-page report is still available via the "Download
        // Image" button / PDF report.
        $image = $pages[0];
        foreach (array_slice($pages, 1) as $extraPage) {
            imagedestroy($extraPage);
        }

        ob_start();
        imagejpeg($image, null, 90);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }

    /**
     * Shared data-gathering for both the PDF (generateReport) and JPEG
     * (generateImageReport) exports, so the two can never drift out of
     * sync with each other. Field names match the reports.system-status
     * blade's variable names 1:1 so the PDF branch can hand the array
     * straight to the view.
     */
    private function buildReportContext(): array
    {
        [$airQualityData, $seismicData] = $this->buildDashboardData();

        $idleThresholdMinutes    = 2;
        $offlineThresholdMinutes = 3;

        $airQualityCounts = $this->annotateStatus($airQualityData, $idleThresholdMinutes, $offlineThresholdMinutes);
        $seismicCounts    = $this->annotateStatus($seismicData, $idleThresholdMinutes, $offlineThresholdMinutes);

        // Camera/Lead Sensor counts weren't part of this report before —
        // needed now for the station status pie charts below, and for the
        // "Stations Status Summary" table to stay consistent with them.
        $cameraCounts     = $this->getCameraStatusCounts();
        $leadSensorCounts = $this->getLeadSensorStatusCounts();

        // Full per-device lists (not just counts) so the report can list
        // individual offline cameras/lead sensors the same way it already
        // does for Air Quality/Seismic stations. buildLeadSensorData()'s
        // ping results are cached for 15s (see its doc comment), so this
        // second call — after getLeadSensorStatusCounts() already
        // triggered one — reuses that cache instead of re-pinging.
        $cameraData     = $this->buildCameraData();
        $leadSensorData = $this->buildLeadSensorData();

        $generatedAt = now()->timezone('Asia/Manila');

        // $request->user() only resolves if the auth guard actually
        // populated the request — this app doesn't always rely on that
        // (see ServicesController::action(), which falls back to
        // session('username') for the exact same reason). Match that
        // pattern here instead of defaulting straight to 'Unknown user'.
        $generatedBy = optional(Auth::user())->name
            ?? optional(Auth::user())->username
            ?? session('username')
            ?? 'Unknown user';

        $health        = $this->buildSystemHealth();
        $systemSummary = $this->buildSystemSummary();

        // Same "X/Y DIMMs · total" vs "total (DIMM count needs sudo)"
        // formatting the dashboard's summary-memory tile uses — kept in
        // sync here rather than in the blade so the PDF/JPEG and live view
        // never phrase this differently.
        $memoryText = $systemSummary['memory']['available']
            ? $systemSummary['memory']['slots_used'] . '/' . $systemSummary['memory']['slots_total']
                . ' DIMMs · ' . $systemSummary['memory']['total_label']
            : $systemSummary['memory']['total_label'] . ' (DIMM count needs sudo)';

        $uptimeParts = [];
        if ($health['uptime']['days'] > 0)  $uptimeParts[] = $health['uptime']['days'] . 'd';
        if ($health['uptime']['hours'] > 0) $uptimeParts[] = $health['uptime']['hours'] . 'h';
        $uptimeParts[]     = $health['uptime']['minutes'] . 'm';
        $systemUptimeHuman = implode(' ', $uptimeParts);

        // buildSystemHealth()'s disk.percent is "% used" (matches the live
        // dashboard's red/amber/green bars, high = bad). The report's
        // Good/Warning/Critical bands run the other direction (high =
        // good), so what we hand the report is the inverse: % of the disk
        // that's still free.
        $storageTotalGb = round($health['disk']['total_bytes'] / (1024 ** 3), 1);
        $storageUsedGb  = round($health['disk']['used_bytes'] / (1024 ** 3), 1);
        $storagePercent = $health['disk']['total_bytes']
            ? round(100 - $health['disk']['percent'], 1)
            : null;

        $mqtt     = $this->checkUnitStatus('mosquitto.service');
        $database = $this->checkUnitStatus('postgresql.service');
        $ems      = $this->checkUnitStatus('ems.target');

        return [
            'airQualityData'   => $airQualityData,
            'seismicData'      => $seismicData,
            'airQualityCounts' => $airQualityCounts,
            'seismicCounts'    => $seismicCounts,
            'cameraCounts'     => $cameraCounts,
            'leadSensorCounts' => $leadSensorCounts,
            'cameraData'       => $cameraData,
            'leadSensorData'   => $leadSensorData,
            'generatedAt'      => $generatedAt,
            'generatedBy'      => $generatedBy,

            // Hardware/OS identity — same buildSystemSummary() data the
            // live dashboard's "System Summary" tile shows. Exposed both
            // as the raw array (systemSummary) for blade sections that
            // read it directly the way index.blade.php does, and as
            // flattened keys below for the parts of the report that
            // predate that array (e.g. memoryText's DIMM-count phrasing).
            'systemSummary' => $systemSummary,
            'deviceModel'  => $systemSummary['device_model'],
            'cpuModel'     => $systemSummary['cpu_model'],
            'osVersion'    => $systemSummary['os_version'],
            'memoryText'   => $memoryText,
            'storageType'  => $systemSummary['storage'],
            'networkPorts' => $systemSummary['network']['ports'],

            'systemUptimeHuman' => $systemUptimeHuman,
            'storagePercent'    => $storagePercent,
            'storageUsedGb'     => $storageUsedGb,
            'storageTotalGb'    => $storageTotalGb,

            'mqttOnline'         => $mqtt['running'],
            'mqttStatusText'     => $mqtt['active'],
            'databaseOnline'     => $database['running'],
            'databaseStatusText' => $database['active'],
            'emsOnline'          => $ems['running'],
            'emsStatusText'      => $ems['active'],
        ];
    }

    /**
     * The aq/seismic database connections store data_time/time as naive
     * UTC (no offset in the string), while the server/app displays in
     * Asia/Manila (UTC+8). Left unconverted, the dashboard's "Latest"
     * column silently showed the raw UTC value as if it were already
     * local time — e.g. reading 05:31 AM when the server clock actually
     * read 01:28 PM. This normalizes every installed_at/latest_at value
     * to a Manila-local string as soon as it leaves the DB, so both the
     * server-rendered first load and the JSON used by AJAX/PDF are
     * already correct — no timezone math left for the blade/JS to get
     * wrong.
     */
    private function toManila($rawUtcTimestamp): ?string
    {
        if (empty($rawUtcTimestamp)) {
            return null;
        }

        return \Carbon\Carbon::parse($rawUtcTimestamp, 'UTC')
            ->timezone('Asia/Manila')
            ->format('Y-m-d H:i:s');
    }

    /**
     * Shared query/merge logic for both the live dashboard and the PDF
     * report, so the two never drift out of sync.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: \Illuminate\Support\Collection}
     */
    /**
     * Water level stations with their reading stats, in the same shape as
     * buildDashboardData()'s air quality / seismic items (station, ip,
     * installed_at, latest_at, total) so the dashboard tables, charts and
     * annotateStatus() treat all three alike. Also carries the latest
     * reading and the coordinates CityWatch needs.
     *
     * Stations live in IOT_water_level.stations (WaterLevel model, soft
     * deletes excluded) and readings in IOT_water_level.sensor_data. A
     * gateway that hasn't run the sensor_data migration yet simply shows
     * every station without data instead of erroring.
     */
    private function buildWaterLevelData(): \Illuminate\Support\Collection
    {
        try {
            $stations = WaterLevel::orderBy('station_mn')->get();
        } catch (\Throwable $e) {
            // water_level connection not configured (WATER_LEVEL_DB_NAME
            // missing from scripts/.env) or database not created yet.
            report($e);
            return collect();
        }

        if ($stations->isEmpty()) {
            return collect();
        }

        $readings = collect();
        $latest   = collect();
        if (Schema::connection('water_level')->hasTable('sensor_data')) {
            [$readings, $latest] = $this->remember('dashboard.water_level_readings', 30, fn () => [DB::connection('water_level')
                ->table('sensor_data')
                ->select(
                    'station_mn',
                    DB::raw('MIN(recorded_at) as installed_at'),
                    DB::raw('MAX(recorded_at) as latest_at'),
                    DB::raw('COUNT(*) as total')
                )
                ->groupBy('station_mn')
                ->get()
                ->keyBy('station_mn'),
                collect(DB::connection('water_level')->select('
                    SELECT DISTINCT ON (station_mn) station_mn, water_level, battery_voltage, temperature
                    FROM sensor_data
                    ORDER BY station_mn, recorded_at DESC
                '))
                ->keyBy('station_mn')]);
        }

        return $stations
            ->map(function ($station) use ($readings, $latest) {
                $reading = $readings->get($station->station_mn);
                $last    = $latest->get($station->station_mn);

                return (object) [
                    'station_mn'      => $station->station_mn,
                    'station'         => $station->station_name ?: $station->station_mn,
                    'ip'              => $station->lead_ip,
                    'location'        => $station->location,
                    'latitude'        => $station->latitude,
                    'longitude'       => $station->longitude,
                    'enabled'         => (bool) $station->enabled,
                    'installed_at'    => $this->toManila($reading->installed_at ?? null),
                    'latest_at'       => $this->toManila($reading->latest_at ?? null),
                    'total'           => (int) ($reading->total ?? 0),
                    'water_level'     => isset($last->water_level) ? round((float) $last->water_level, 2) : null,
                    'battery_voltage' => isset($last->battery_voltage) ? round((float) $last->battery_voltage, 2) : null,
                    'temperature'     => isset($last->temperature) ? round((float) $last->temperature, 1) : null,
                    // Status thresholds follow the station's reporting
                    // interval: online within one interval (+2 min for SMS
                    // delivery), idle until a second interval is missed.
                    'report_interval_minutes' => $interval = max(1, (int) ($station->report_interval_minutes ?? 15)),
                    'online_within_minutes'   => $interval + 2,
                    'idle_within_minutes'     => 2 * $interval + 2,
                ];
            })
            ->sortByDesc('total')
            ->values();
    }

    /**
     * pingHosts() with a short cache, same 15s window as the lead sensor
     * pings (see buildLeadSensorData()).
     *
     * @param string[] $ips
     * @return array<string,bool>
     */
    /**
     * TCP reachability: a host counts as up if any of its ports accepts a
     * connection. All connections are opened at once (non-blocking), so the
     * whole check takes at most $timeout seconds however many hosts there
     * are.
     *
     * @param array<string, int[]> $targets ip => ports
     * @return array<string, bool> ip => reachable
     */
    private function tcpReachable(array $targets, float $timeout = 2.0): array
    {
        $results = array_fill_keys(array_keys($targets), false);
        $pending = [];

        foreach ($targets as $ip => $ports) {
            foreach ($ports as $port) {
                $host = str_contains($ip, ':') ? "[{$ip}]" : $ip;
                $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $errstr, $timeout, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
                if ($socket !== false) {
                    stream_set_blocking($socket, false);
                    $pending[] = ['ip' => $ip, 'socket' => $socket];
                }
            }
        }

        $deadline = microtime(true) + $timeout;
        while ($pending && ($left = $deadline - microtime(true)) > 0) {
            $write = array_column($pending, 'socket');
            $read = $except = null;
            if (@stream_select($read, $write, $except, (int) $left, (int) (fmod($left, 1) * 1e6)) === false || !$write) {
                break;
            }
            foreach ($pending as $i => $p) {
                if (in_array($p['socket'], $write, true)) {
                    // Writable means the connect finished; a refused
                    // connect also turns writable, so confirm there's a peer.
                    if (stream_socket_get_name($p['socket'], true) !== false) {
                        $results[$p['ip']] = true;
                    }
                    fclose($p['socket']);
                    unset($pending[$i]);
                }
            }
        }

        foreach ($pending as $p) {
            fclose($p['socket']);
        }

        return $results;
    }

    /**
     * Cache::remember() that never fails the caller. The scheduled tasks
     * (Telegram alerts and digest, device tracker) use these lookups too,
     * and when the scheduler runs as a user that can't write the cache
     * folder (owned by www-data), Cache::remember() threw "Permission
     * denied" and the whole task died without sending anything. On any
     * cache error the value is just computed fresh.
     */
    private function remember(string $key, int $seconds, \Closure $compute)
    {
        try {
            return Cache::remember($key, $seconds, $compute);
        } catch (\Throwable $e) {
            $value = $compute();
            // The log file may not be writable by this user either.
            try {
                report($e);
            } catch (\Throwable) {
            }
            return $value;
        }
    }

    private function pingHostsCached(string $cacheKey, array $ips): array
    {
        if (empty($ips)) {
            return [];
        }

        return $this->remember($cacheKey, 15, fn () => $this->pingHosts($ips));
    }

    private function buildDashboardData(): array
    {
        // ---------- Air Quality ----------
        $stations = Station::orderBy('station_mn')->get();

        // Grouping by station_mn ALONE (not station_mn + ip_address) is
        // deliberate: if a station's ip_address ever changes in sensor_data
        // (DHCP reassignment, reconnect, etc.), grouping by both columns
        // splits one station's readings into two groups, and the keyBy()
        // below would silently keep only one of them — freezing
        // installed_at/latest_at even while the other group keeps growing.
        $hasAqReadings = Schema::connection('aq')->hasTable('sensor_data');
        // shortcut: aggregates scan the whole table, so cache 30s (page load + /dashboard/data + 20s poll share one run); move to a continuous aggregate if still slow.
        $aqReadings = $hasAqReadings ? $this->remember('dashboard.aq_readings', 30, fn () => DB::connection('aq')
            ->table('sensor_data')
            ->select(
                'station_mn',
                DB::raw('MIN(data_time) as installed_at'),
                DB::raw('MAX(data_time) as latest_at'),
                DB::raw('COUNT(*) as total')
            )
            ->groupBy('station_mn')
            ->get()
            ->keyBy('station_mn')) : collect();

        $airQualityData = $stations
            ->map(function ($station) use ($aqReadings) {
                $reading = $aqReadings->get($station->station_mn);

                return (object) [
                    'station_mn'   => $station->station_mn,
                    'station'      => $station->station_name ?: $station->station_mn,
                    'ip' => $station->lead_ip,   // always use the station record's IP
                    // TODO: swap for a real location/address column on the
                    // stations table if one exists — currently falling
                    // back to the IP, same as the rest of the dashboard.
                    'location'     => $station->location ?? $station->lead_ip ?? '—',
                    'installed_at' => $this->toManila($reading->installed_at ?? null),
                    'latest_at'    => $this->toManila($reading->latest_at ?? null),
                    'total'        => $reading->total ?? 0,
                ];
            })
            ->sortByDesc('total')
            ->values();

        // ---------- Seismic ----------
        // DISTINCT over all of station_metrics is slow; new stations only need picking up within a minute.
        $this->remember('dashboard.seismic_sync', 60, function () {
            $this->syncNewSeismicStations();
            return true;
        });

        $seismicStations = SeismicStation::orderBy('station_id')->get();

        // Grouped by station_id alone — same reasoning as the air quality
        // query above. station_name is never read off $reading downstream
        // (the display uses $station->station_name from the local
        // seismic_stations registry instead), so it's safe to drop here.
        // station_metrics holds ~50M rows: COUNT(*) takes seconds, so totals refresh every
        // 10 min; first/latest times stay live via LIMIT 1 on idx_station_metrics_station_time.
        $hasMetrics = Schema::connection('seismic')->hasTable('station_metrics');
        $seismicTotals = $hasMetrics ? $this->remember('dashboard.seismic_totals', 600, fn () => DB::connection('seismic')
            ->table('station_metrics')
            ->select('station_id', DB::raw('COUNT(*) as total'))
            ->groupBy('station_id')
            ->pluck('total', 'station_id')
            ->all()) : [];
        $edgeTime = fn ($id, $dir) => DB::connection('seismic')->table('station_metrics')
            ->where('station_id', $id)->orderBy('time', $dir)->value('time');
        $seismicReadings = $hasMetrics ? $seismicStations->mapWithKeys(fn ($station) => [$station->station_id => (object) [
            'installed_at' => $edgeTime($station->station_id, 'asc'),
            'latest_at'    => $edgeTime($station->station_id, 'desc'),
            'total'        => $seismicTotals[$station->station_id] ?? 0,
        ]]) : collect();

        $seismicData = $seismicStations
            ->map(function ($station) use ($seismicReadings) {
                $reading = $seismicReadings->get($station->station_id);

                return (object) [
                    'station_id'   => $station->station_id,
                    'station'      => $station->station_name ?: $station->station_id,
                    'ip'           => $station->station_id,
                    'location'     => ($station->latitude !== null && $station->longitude !== null)
                        ? number_format((float) $station->latitude, 4) . ', ' . number_format((float) $station->longitude, 4)
                        : '—',
                    'installed_at' => $this->toManila($reading->installed_at ?? null),
                    'latest_at'    => $this->toManila($reading->latest_at ?? null),
                    'total'        => $reading->total ?? 0,
                ];
            })
            ->sortByDesc('total')
            ->values();

        return [$airQualityData, $seismicData];
    }

    /**
     * Reads CPU / Memory / Storage / Uptime from /proc and disk_*_space().
     * Same logic that used to live inline in index.blade.php — pulled out
     * here so the AJAX data() endpoint can refresh these tiles too instead
     * of only the station tables. Falls back to zeros/"—" on platforms
     * without /proc (e.g. shared hosting, Windows) exactly as before.
     *
     * @return array{cpu: array, memory: array, disk: array, uptime: array}
     */
    private function windowsSystemData(): array
    {
        return Cache::remember('dashboard.windows_system', 15, function () {
            $process = new Process(['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', base_path('scripts/system-health.ps1')]);
            $process->setTimeout(15);
            try {
                $process->mustRun();
                return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable $e) {
                report($e);
                return [];
            }
        });
    }

    private function buildSystemHealth(): array
    {
        $barColor = function ($percent) {
            if ($percent >= 85) return ['text' => 'text-red-400', 'bar' => 'bg-red-500'];
            if ($percent >= 60) return ['text' => 'text-amber-400', 'bar' => 'bg-amber-500'];
            return ['text' => 'text-munti-green-400', 'bar' => 'bg-munti-green-500'];
        };

        // Storage (root filesystem)
        $diskTotal   = @disk_total_space(PHP_OS_FAMILY === 'Windows' ? base_path() : '/') ?: 0;
        $diskFree    = @disk_free_space(PHP_OS_FAMILY === 'Windows' ? base_path() : '/') ?: 0;
        $diskUsed    = $diskTotal ? $diskTotal - $diskFree : 0;
        $diskPercent = $diskTotal ? round(($diskUsed / $diskTotal) * 100, 1) : 0;

        // Memory
        $memTotal = 0;
        $memAvailable = 0;
        if (@is_readable('/proc/meminfo')) {
            foreach (file('/proc/meminfo') as $line) {
                if (str_starts_with($line, 'MemTotal:')) {
                    $memTotal = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT) * 1024;
                }
                if (str_starts_with($line, 'MemAvailable:')) {
                    $memAvailable = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT) * 1024;
                }
            }
        }
        $memUsed    = $memTotal ? $memTotal - $memAvailable : 0;
        $memPercent = $memTotal ? round(($memUsed / $memTotal) * 100, 1) : 0;

        // CPU (approximated from 1-minute load average / core count)
        $cpuCores = 1;
        if (@is_readable('/proc/cpuinfo')) {
            $cpuCores = max(1, substr_count(file_get_contents('/proc/cpuinfo'), 'processor'));
        }
        $load = function_exists('sys_getloadavg') ? sys_getloadavg() : false;
        $load = $load ?: [0, 0, 0];
        $cpuPercent = round(min(($load[0] / $cpuCores) * 100, 100), 1);

        // Uptime
        $uptimeSeconds = 0;
        if (@is_readable('/proc/uptime')) {
            $uptimeSeconds = (int) floatval(explode(' ', file_get_contents('/proc/uptime'))[0]);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $windows = $this->windowsSystemData();
            $memTotal = $windows['total_memory'] ?? 0;
            $memUsed = max(0, $memTotal - ($windows['free_memory'] ?? 0));
            $memPercent = $memTotal ? round($memUsed / $memTotal * 100, 1) : 0;
            $cpuPercent = $windows['cpu_percent'] ?? 0;
            $cpuCores = $windows['cores'] ?? 1;
            $uptimeSeconds = isset($windows['boot_time']) ? max(0, time() - strtotime($windows['boot_time'])) : 0;
        }

        return [
            'cpu' => [
                'percent' => $cpuPercent,
                'cores'   => $cpuCores,
                'load'    => round($load[0], 2),
                'colors'  => $barColor($cpuPercent),
            ],
            'memory' => [
                'percent' => $memPercent,
                'used'    => $this->formatBytes($memUsed),
                'total'   => $this->formatBytes($memTotal),
                'colors'  => $barColor($memPercent),
            ],
            'disk' => [
                'percent'     => $diskPercent,
                'used'        => $this->formatBytes($diskUsed),
                'total'       => $this->formatBytes($diskTotal),
                // Raw bytes alongside the formatted strings above, so
                // generateReport() can compute a precise GB figure for the
                // PDF without re-parsing "120.5 GB" back into a number.
                'used_bytes'  => $diskUsed,
                'total_bytes' => $diskTotal,
                'colors'      => $barColor($diskPercent),
            ],
            'uptime' => [
                'since'   => $uptimeSeconds ? now()->subSeconds($uptimeSeconds)->format('F d, Y') : null,
                'days'    => intdiv($uptimeSeconds, 86400),
                'hours'   => intdiv($uptimeSeconds % 86400, 3600),
                'minutes' => intdiv($uptimeSeconds % 3600, 60),
            ],
        ];
    }

    /**
     * Hardware/OS identity info for the "System Summary" tile — device
     * model, CPU model, OS version, DIMM count, storage type, network
     * ports. Unlike buildSystemHealth() (live percentages, re-read every
     * poll), this is essentially static between reboots, so it's cached
     * for 5 minutes rather than re-run on every request. The 5 minute
     * window is short enough that a NIC being unplugged still shows up
     * promptly, but long enough to avoid shelling out to dmidecode/lsblk
     * on every AJAX poll.
     *
     * DIMM detail requires dmidecode, which needs root. If the web
     * server user doesn't have passwordless sudo for it, memory falls
     * back to just the total RAM (from /proc/meminfo, no root needed)
     * with a note — it never breaks the rest of the tile. To enable full
     * DIMM detail, add a sudoers rule for whatever user PHP-FPM/Apache
     * runs as, e.g.:
     *   echo 'www-data ALL=(root) NOPASSWD: /usr/sbin/dmidecode' | sudo tee /etc/sudoers.d/dashboard-dmidecode
     *
     * @return array{device_model: string, cpu_model: string, os_version: string, memory: array, storage: string, network: array}
     */
    private function buildSystemSummary(): array
    {
        return $this->remember('dashboard.system_summary', 300, function () {
            if (PHP_OS_FAMILY === 'Windows') {
                $data = $this->windowsSystemData();
                $ports = array_map(function ($port) {
                    $port['status'] = $port['active'] ? 'up' : 'down';
                    $port['colors'] = $port['active']
                        ? ['bg' => 'bg-munti-green-500', 'text' => 'text-munti-green-400']
                        : ['bg' => 'bg-surface-600', 'text' => 'text-text-500'];
                    return $port;
                }, $data['ports'] ?? []);
                return [
                    'device_model' => $data['device_model'] ?? 'Unavailable',
                    'cpu_model' => $data['cpu_model'] ?? 'Unavailable',
                    'os_version' => $data['os_version'] ?? php_uname(),
                    'storage' => $data['storage'] ?? 'Unavailable',
                    'memory' => ['available' => !empty($data['sticks']), 'slots_used' => count($data['sticks'] ?? []), 'slots_total' => $data['slots_total'] ?? null, 'sticks' => $data['sticks'] ?? [], 'total_label' => $this->formatBytes($data['total_memory'] ?? 0), 'note' => empty($data) ? 'Windows hardware information unavailable' : null],
                    'network' => ['ports' => $ports, 'used' => count(array_filter($ports, fn ($port) => $port['active'])), 'total' => count($ports)],
                ];
            }
            $ports = $this->detectNetworkPorts();

            return [
                'device_model' => $this->detectDeviceModel(),
                'cpu_model'    => $this->detectCpuModel(),
                'os_version'   => $this->detectOsVersion(),
                'memory'       => $this->detectMemoryDimms(),
                'storage'      => $this->detectStorageType(),
                'network'      => [
                    'ports' => $ports,
                    'used'  => count(array_filter($ports, fn ($port) => $port['active'])),
                    'total' => count($ports),
                ],
            ];
        });
    }

    /**
     * Raspberry Pi and most ARM SBCs expose the board model via the
     * device tree — world-readable, no root needed. Standard x86
     * servers/desktops expose it via DMI sysfs entries instead, which
     * (unlike the dmidecode binary) are also world-readable on almost
     * every distro.
     */
    private function detectDeviceModel(): string
    {
        if (@is_readable('/proc/device-tree/model')) {
            $model = trim(str_replace("\0", '', file_get_contents('/proc/device-tree/model')));
            if ($model !== '') {
                return $model;
            }
        }

        $vendor = @is_readable('/sys/devices/virtual/dmi/id/sys_vendor')
            ? trim(file_get_contents('/sys/devices/virtual/dmi/id/sys_vendor')) : '';
        $product = @is_readable('/sys/devices/virtual/dmi/id/product_name')
            ? trim(file_get_contents('/sys/devices/virtual/dmi/id/product_name')) : '';
        $combined = trim("$vendor $product");

        return $combined !== '' ? $combined : 'Unknown Device';
    }

    /**
     * lscpu (util-linux, present on virtually every distro incl.
     * Raspberry Pi OS) is far more reliable across architectures than
     * hand-parsing /proc/cpuinfo: on ARM it decodes the CPU
     * implementer/part fields against a known-core database (e.g.
     * "Cortex-A72") even when /proc/cpuinfo itself has no "model name"
     * line, which is exactly the case on Raspberry Pi OS kernels since
     * Bookworm — they dropped the old "Hardware" field in favor of a
     * plain "Model" line. /proc/cpuinfo is kept as a fallback (with
     * every field name different kernels have used for this) in case
     * lscpu isn't installed.
     */
    private function detectCpuModel(): string
    {
        $lscpu = new Process(['lscpu']);
        $lscpu->setTimeout(5);
        $lscpu->run();
        if ($lscpu->isSuccessful() && preg_match('/^\s*Model name:\s*(.+)$/mi', $lscpu->getOutput(), $match)) {
            $model = trim($match[1]);
            if ($model !== '') {
                return $model;
            }
        }

        if (@is_readable('/proc/cpuinfo')) {
            $cpuinfo = file_get_contents('/proc/cpuinfo');
            foreach (['model name', 'Model', 'Hardware', 'cpu model'] as $field) {
                if (preg_match('/^' . preg_quote($field, '/') . '\s*:\s*(.+)$/mi', $cpuinfo, $match)) {
                    $value = trim($match[1]);
                    if ($value !== '') {
                        return $value;
                    }
                }
            }
        }

        return 'Unknown CPU';
    }

    private function detectOsVersion(): string
    {
        $pretty = null;

        if (@is_readable('/etc/os-release')) {
            foreach (file('/etc/os-release') as $line) {
                if (str_starts_with($line, 'PRETTY_NAME=')) {
                    $pretty = trim(explode('=', $line, 2)[1], " \t\n\r\0\x0B\"");
                    break;
                }
            }
        }

        $kernel = php_uname('r');

        return ($pretty ?: 'Unknown OS') . ($kernel ? " (kernel {$kernel})" : '');
    }

    /**
     * Same MemTotal parse buildSystemHealth() does — duplicated rather
     * than shared so this method still works (with a total-RAM-only
     * answer) even in contexts where buildSystemHealth() isn't called.
     */
    private function readMemTotalBytes(): int
    {
        $memTotal = 0;
        if (@is_readable('/proc/meminfo')) {
            foreach (file('/proc/meminfo') as $line) {
                if (str_starts_with($line, 'MemTotal:')) {
                    $memTotal = (int) filter_var($line, FILTER_SANITIZE_NUMBER_INT) * 1024;
                    break;
                }
            }
        }
        return $memTotal;
    }

    /**
     * DIMM-level detail (slot count, size, type, speed per stick) needs
     * dmidecode, which needs root. `sudo -n` fails immediately instead
     * of hanging on a password prompt if the sudoers rule (see
     * buildSystemSummary() docblock) hasn't been set up — in that case
     * we still return the total RAM figure, just without slot detail.
     */
    private function detectMemoryDimms(): array
    {
        $totalLabel = $this->formatBytes($this->readMemTotalBytes());

        $process = new Process(['sudo', '-n', 'dmidecode', '-t', 'memory']);
        $process->setTimeout(5);
        $process->run();

        if (!$process->isSuccessful()) {
            return [
                'available'   => false,
                'slots_used'  => null,
                'slots_total' => null,
                'sticks'      => [],
                'total_label' => $totalLabel,
                'note'        => 'DIMM detail requires dmidecode + sudo access',
            ];
        }

        // dmidecode separates each record with a blank line; "Memory
        // Device" (DMI type 17) is one physical slot, populated or not —
        // distinct from "Physical Memory Array" (type 16), which
        // describes the slot bank as a whole and isn't per-stick.
        $records    = preg_split('/\n\s*\n/', $process->getOutput());
        $sticks     = [];
        $slotsTotal = 0;

        foreach ($records as $record) {
            if (!str_contains($record, 'Memory Device')) {
                continue;
            }
            $slotsTotal++;

            if (preg_match('/Size:\s*(.+)/', $record, $sizeMatch) && !str_contains($sizeMatch[1], 'No Module Installed')) {
                preg_match('/Type:\s*(.+)/', $record, $typeMatch);
                preg_match('/Speed:\s*(.+)/', $record, $speedMatch);
                preg_match('/Locator:\s*(.+)/', $record, $locatorMatch);

                $sticks[] = [
                    'locator' => trim($locatorMatch[1] ?? '—'),
                    'size'    => trim($sizeMatch[1]),
                    'type'    => trim($typeMatch[1] ?? '—'),
                    'speed'   => trim($speedMatch[1] ?? '—'),
                ];
            }
        }

        return [
            'available'   => true,
            'slots_used'  => count($sticks),
            'slots_total' => $slotsTotal,
            'sticks'      => $sticks,
            'total_label' => $totalLabel,
            'note'        => null,
        ];
    }

    /**
     * Resolves the block device backing the root filesystem, then reads
     * whether it's rotational and what transport it's on to label it
     * (e.g. "SSD NVMe", "HDD SATA", "SSD eMMC/SD"). Uses lsblk's PKNAME
     * to walk a partition back to its parent disk rather than
     * hand-rolling a regex for every naming scheme (sda2, nvme0n1p1,
     * mmcblk0p2 all differ).
     */
    private function detectStorageType(): string
    {
        $findmnt = new Process(['findmnt', '-no', 'SOURCE', '/']);
        $findmnt->setTimeout(5);
        $findmnt->run();
        $source = trim($findmnt->getOutput());

        if ($source === '') {
            return 'Unknown';
        }

        $parentLookup = new Process(['lsblk', '-no', 'PKNAME', $source]);
        $parentLookup->setTimeout(5);
        $parentLookup->run();
        $parent = trim($parentLookup->getOutput());
        // No parent means root sits directly on a whole disk with no
        // partition table — the source itself is already the disk.
        $disk = $parent !== '' ? $parent : basename($source);

        $diskInfo = new Process(['lsblk', '-dno', 'ROTA,TRAN', "/dev/{$disk}"]);
        $diskInfo->setTimeout(5);
        $diskInfo->run();
        [$rotational, $transport] = array_pad(preg_split('/\s+/', trim($diskInfo->getOutput())), 2, '');

        $transportLabel = match (true) {
            $transport === 'nvme' => 'NVMe',
            $transport === 'sata' => 'SATA',
            $transport === 'usb'  => 'USB',
            $transport === 'mmc' || str_starts_with($disk, 'mmcblk') => 'eMMC/SD',
            $transport !== ''     => strtoupper($transport),
            default => '',
        };
        $mediaLabel = $rotational === '0' ? 'SSD' : ($rotational === '1' ? 'HDD' : '');

        return trim("$mediaLabel $transportLabel") ?: 'Unknown';
    }

    /**
     * Lists physical network interfaces (skips loopback and virtual
     * interfaces like docker bridges/veth pairs, identified by the
     * absence of a /sys/class/net/<iface>/device link back to real
     * hardware) with link state, speed, and IPv4 address in CIDR
     * notation. Speed is only read while a link is up — sysfs returns
     * garbage for a down interface's speed. Color/active are
     * precomputed here (rather than in the view) to match the rest of
     * this file's pattern of keeping status-color logic in one place:
     *   - green: link up and an IPv4 address is assigned
     *   - amber: link up but no address yet (e.g. still negotiating DHCP)
     *   - gray:  link down / cable unplugged
     */
    private function detectNetworkPorts(): array
    {
        $ports = [];
        $interfaces = @scandir('/sys/class/net') ?: [];

        foreach ($interfaces as $iface) {
            if ($iface === '.' || $iface === '..' || $iface === 'lo') {
                continue;
            }
            if (!@file_exists("/sys/class/net/{$iface}/device")) {
                continue;
            }

            $operstate = @is_readable("/sys/class/net/{$iface}/operstate")
                ? trim(file_get_contents("/sys/class/net/{$iface}/operstate"))
                : 'unknown';

            $speed = null;
            if ($operstate === 'up' && @is_readable("/sys/class/net/{$iface}/speed")) {
                $speedMbps = (int) trim(@file_get_contents("/sys/class/net/{$iface}/speed"));
                if ($speedMbps > 0) {
                    $speed = $speedMbps >= 1000
                        ? round($speedMbps / 1000, 1) . ' Gbps'
                        : $speedMbps . ' Mbps';
                }
            }

            $cidr   = $this->detectInterfaceCidr($iface);
            $active = $operstate === 'up';

            $ports[] = [
                'name'    => $iface,
                'status'  => $operstate,
                'speed'   => $speed,
                'ip_cidr' => $cidr,
                'active'  => $active,
                'colors'  => match (true) {
                    $active && $cidr !== null => ['bg' => 'bg-munti-green-500', 'text' => 'text-munti-green-400'],
                    $active                   => ['bg' => 'bg-amber-500', 'text' => 'text-amber-400'],
                    default                   => ['bg' => 'bg-surface-600', 'text' => 'text-text-500'],
                },
            ];
        }

        return $ports;
    }

    /**
     * Reads an interface's IPv4 address + prefix length and returns it
     * as CIDR notation (e.g. "192.168.1.42/24"). Prefers `ip -j` (JSON
     * output, iproute2 4.14+) for clean structured parsing; falls back
     * to scraping the plain-text output of the same command for older
     * iproute2 builds without -j support. Null if the interface has no
     * IPv4 address (down, or up but not yet configured).
     */
    private function detectInterfaceCidr(string $iface): ?string
    {
        $json = new Process(['ip', '-j', 'addr', 'show', $iface]);
        $json->setTimeout(5);
        $json->run();

        if ($json->isSuccessful()) {
            $data = json_decode($json->getOutput(), true);
            foreach ($data[0]['addr_info'] ?? [] as $addr) {
                if (($addr['family'] ?? null) === 'inet' && !empty($addr['local'])) {
                    return $addr['local'] . '/' . ($addr['prefixlen'] ?? 32);
                }
            }
            return null;
        }

        $text = new Process(['ip', 'addr', 'show', $iface]);
        $text->setTimeout(5);
        $text->run();
        if ($text->isSuccessful() && preg_match('/inet\s+(\d{1,3}(?:\.\d{1,3}){3}\/\d{1,2})/', $text->getOutput(), $match)) {
            return $match[1];
        }

        return null;
    }

    /**
     * Duplicated (deliberately, in miniature) from ServicesController's
     * runQuiet()/statusFor() rather than shared — this report only needs
     * a running/stopped bool plus the raw `systemctl is-active` word for
     * three fixed units, not the enabled-state or start/stop/restart
     * machinery ServicesController owns for the managed-services page.
     * Same rule MaintenanceController already follows for its nmcli
     * duplication: pull this into a shared trait/service if a third
     * consumer needs the same check.
     */
    private function checkUnitStatus(string $unit): array
    {
        $process = new Process(['systemctl', 'is-active', $unit]);
        $process->setTimeout(5);
        // is-active exits non-zero for inactive/failed units — expected,
        // stdout ("inactive", "failed", etc.) is still what we want.
        $process->run();
        $active = trim($process->getOutput()) ?: 'unknown';

        return [
            'active'  => $active,
            'running' => $active === 'active',
        ];
    }

    /**
     * Same byte-formatting helper previously inline in the blade view.
     */
    private function formatBytes($bytes, int $decimals = 1): string
    {
        if (!$bytes) return '0 GB';
        $units  = ['B', 'KB', 'MB', 'GB', 'TB'];
        $factor = (int) floor((strlen((string) (int) $bytes) - 1) / 3);
        $factor = max(0, min($factor, count($units) - 1));
        return sprintf("%.{$decimals}f", $bytes / (1024 ** $factor)) . ' ' . $units[$factor];
    }

    /**
     * Attaches an ->status ('online'|'idle'|'offline') to every item in the
     * collection based on how long ago its last reading came in, and
     * returns the tallies. Same thresholds as the dashboard blade view.
     */
    private function annotateStatus($collection, int $idleThresholdMinutes, int $offlineThresholdMinutes): array
    {
        $counts = ['online' => 0, 'idle' => 0, 'offline' => 0];

        foreach ($collection as $item) {
            $status = 'offline';
            if (!empty($item->latest_at)) {
                // $item->latest_at has already been normalized to an
                // Asia/Manila-local string by toManila() in
                // buildDashboardData(), so it must be parsed with that
                // timezone explicitly — parsing without it would fall
                // back to the app's default timezone and reintroduce an
                // 8-hour skew into the online/idle/offline calculation.
                $minutesAgo = \Carbon\Carbon::parse($item->latest_at, 'Asia/Manila')->diffInMinutes(now());
                // Stations that report on their own interval (water level
                // GSM sensors) carry their own thresholds.
                if ($minutesAgo <= ($item->online_within_minutes ?? $idleThresholdMinutes)) {
                    $status = 'online';
                } elseif ($minutesAgo <= ($item->idle_within_minutes ?? $offlineThresholdMinutes)) {
                    $status = 'idle';
                }
            }
            $item->status = $status;
            $counts[$status]++;
        }

        return $counts;
    }

    /**
     * Auto-register any seismic station that's already reporting readings
     * into station_metrics (on the 'seismic' connection) but doesn't yet
     * have a row in the local seismic_stations registry — i.e. a station
     * that just came online for the first time. We pull its most recent
     * reading to seed station_name/latitude/longitude/elevation_m so the
     * new registry row isn't blank. This never touches stations that are
     * already registered.
     */
    private function syncNewSeismicStations(): void
    {
        if (! Schema::connection('seismic')->hasTable('station_metrics')) {
            return;
        }

        $registeredIds = SeismicStation::pluck('station_id')->all();

        $unregisteredIds = DB::connection('seismic')
            ->table('station_metrics')
            ->select('station_id')
            ->whereNotIn('station_id', $registeredIds ?: [''])
            ->distinct()
            ->pluck('station_id');

        foreach ($unregisteredIds as $stationId) {
            $latest = DB::connection('seismic')
                ->table('station_metrics')
                ->where('station_id', $stationId)
                ->orderByDesc('time')
                ->first();

            try {
                SeismicStation::firstOrCreate(
                    ['station_id' => $stationId],
                    [
                        'station_name' => $latest->station_name ?? null,
                        'enabled'      => true,
                        'latitude'     => $latest->latitude ?? null,
                        'longitude'    => $latest->longitude ?? null,
                        'elevation_m'  => $latest->elevation_m ?? null,
                    ]
                );
            } catch (\Illuminate\Database\QueryException $e) {
                // Another concurrent request (e.g. a second open dashboard
                // tab auto-refreshing at the same moment) already inserted
                // this station first — safe to ignore.
            }
        }
    }

    // ------------------------------------------------------------------
    // JPEG export (generateImageReport) — GD drawing helpers.
    // Mirrors reports/system-status.blade.php's layout/colors as closely
    // as a fixed-size raster canvas allows.
    // ------------------------------------------------------------------

    /**
     * Renders the system-status report as one or more portrait pages.
     * Returns an array of GD image resources (caller must imagedestroy them).
     */
    private function renderSystemStatusPages(array $ctx): array
    {
        $pages = [];
        $page  = $this->createBlankPage();
        $y     = self::IMAGE_MARGIN;

        // ---- Header (only on first page) ----
        $y = $this->drawImgHeader($page, $ctx['generatedAt'], $ctx['generatedBy'],
                                self::IMAGE_MARGIN, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);

                // ---- System Status ----
        $y = $this->ensureSpace($pages, $page, $y, 220);
        $y += 20;
        $y = $this->drawImgSectionTitle($page, 'System Status',
                                        self::IMAGE_MARGIN, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);

        $storageDetail = isset($ctx['storageUsedGb'], $ctx['storageTotalGb'])
            ? number_format($ctx['storageUsedGb'], 1) . ' GB used of ' . number_format($ctx['storageTotalGb'], 1) . ' GB'
            : '—';
        $storageValue = $ctx['storagePercent'] !== null ? number_format($ctx['storagePercent'], 2) . '% free' : '—';

        [$metricW, $detailW, $valueW, $statusW] = $this->imgColumnWidths(
            self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, [0.22, 0.38, 0.20, 0.20]
        );

        $y = $this->drawImgTable($page, self::IMAGE_MARGIN, $y, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN,
            [
                ['label' => 'Metric', 'width' => $metricW],
                ['label' => 'Detail', 'width' => $detailW],
                ['label' => 'Value',  'width' => $valueW],
                ['label' => 'Status', 'width' => $statusW],
            ],
            [
                ['System Uptime', 'Since last restart', $ctx['systemUptimeHuman'] ?: '—',
                ['badge' => true, 'label' => $this->boolStatusLabel(isset($ctx['systemUptimeHuman'])), 'status' => $this->boolStatusKey(isset($ctx['systemUptimeHuman']))]],
                ['Storage', $storageDetail, $storageValue,
                ['badge' => true, 'label' => $this->storageStatusLabel($ctx['storagePercent']), 'status' => $this->storageStatusKey($ctx['storagePercent'])]],
                ['MQTT Broker (Mosquitto)', 'mosquitto.service', $ctx['mqttStatusText'] ?? '—',
                ['badge' => true, 'label' => $this->boolStatusLabel($ctx['mqttOnline'] ?? null), 'status' => $this->boolStatusKey($ctx['mqttOnline'] ?? null)]],
                ['Database (PostgreSQL)', 'postgresql.service', $ctx['databaseStatusText'] ?? '—',
                ['badge' => true, 'label' => $this->boolStatusLabel($ctx['databaseOnline'] ?? null), 'status' => $this->boolStatusKey($ctx['databaseOnline'] ?? null)]],
                ['EMS Gateway', 'ems.target', $ctx['emsStatusText'] ?? '—',
                ['badge' => true, 'label' => $this->boolStatusLabel($ctx['emsOnline'] ?? null), 'status' => $this->boolStatusKey($ctx['emsOnline'] ?? null)]],
            ]
        );

        $y += 20;
        $y = $this->drawImgHardwareNetwork($page, $ctx, self::IMAGE_MARGIN,
                                        self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);

        /* ENGR */                                
        /* $y = $this->ensureSpace($pages, $page, $y, self::IMAGE_HEIGHT); */

        // ---- Stations Status Summary ----
        $y = $this->ensureSpace($pages, $page, $y, 180);   // need ~180px
        $y += 20;
        $y = $this->drawImgSectionTitle($page, 'Stations Status Summary',
                                        self::IMAGE_MARGIN, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);

        [$catW, $onlineW, $idleW, $offlineW, $totalW] = $this->imgColumnWidths(
            self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, [0.32, 0.17, 0.17, 0.17, 0.17]
        );

        $y = $this->drawImgTable($page, self::IMAGE_MARGIN, $y, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN,
            [
                ['label' => 'Category', 'width' => $catW],
                ['label' => 'Online',   'width' => $onlineW, 'align' => 'center'],
                ['label' => 'Idle',     'width' => $idleW,   'align' => 'center'],
                ['label' => 'Offline',  'width' => $offlineW,'align' => 'center'],
                ['label' => 'Total',    'width' => $totalW,  'align' => 'center'],
            ],
            [
                ['Air Quality', $ctx['airQualityCounts']['online'], $ctx['airQualityCounts']['idle'], $ctx['airQualityCounts']['offline'], $ctx['airQualityData']->count()],
                ['Seismic',     $ctx['seismicCounts']['online'],    $ctx['seismicCounts']['idle'],    $ctx['seismicCounts']['offline'],    $ctx['seismicData']->count()],
                ['Camera',      $ctx['cameraCounts']['online'],     $ctx['cameraCounts']['idle'],     $ctx['cameraCounts']['offline'],     $ctx['cameraData']->count()],
                ['Lead Sensor', $ctx['leadSensorCounts']['online'], $ctx['leadSensorCounts']['idle'], $ctx['leadSensorCounts']['offline'], $ctx['leadSensorData']->count()],
                [
                    'Total',
                    $ctx['airQualityCounts']['online'] + $ctx['seismicCounts']['online'] + $ctx['cameraCounts']['online'] + $ctx['leadSensorCounts']['online'],
                    $ctx['airQualityCounts']['idle']   + $ctx['seismicCounts']['idle']   + $ctx['cameraCounts']['idle']   + $ctx['leadSensorCounts']['idle'],
                    $ctx['airQualityCounts']['offline']+ $ctx['seismicCounts']['offline']+ $ctx['cameraCounts']['offline']+ $ctx['leadSensorCounts']['offline'],
                    $ctx['airQualityData']->count() + $ctx['seismicData']->count() + $ctx['cameraData']->count() + $ctx['leadSensorData']->count(),
                ],
            ]
        );

        // ---- Station Status Overview (mirrors the live dashboard's doughnut cards) ----
        // Kept compact (55px radius, no extra table rows added above) since
        // this report's JPEG/Telegram digest only ever sends page 1 — see
        // buildReportImageJpeg() — so growing this section risks pushing
        // the station tables below onto page 2, where the digest can't see
        // them. If station tables start getting cut off after this change,
        // this section is the first place to trim.
        $y = $this->ensureSpace($pages, $page, $y, 200);
        $y += 20;
        $y = $this->drawImgSectionTitle($page, 'Station Status Overview',
                                        self::IMAGE_MARGIN, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);
        $y += 10;
        $y = $this->drawImgStatusPieRow($page, [
            ['label' => 'Air Quality', 'counts' => $ctx['airQualityCounts']],
            ['label' => 'Seismic',     'counts' => $ctx['seismicCounts']],
            ['label' => 'Camera',      'counts' => $ctx['cameraCounts']],
            ['label' => 'Lead Sensor', 'counts' => $ctx['leadSensorCounts']],
        ], self::IMAGE_MARGIN, self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN, $y);

        // ---- Station tables (side-by-side on first page, continue on next pages if needed) ----
        // Air Quality table – full width
        $y = $this->ensureSpace($pages, $page, $y, 180);   // need ~180px
        $y += 20;
        $y = $this->drawImgAirQualityStationTable(
            $page,
            $ctx['airQualityData'],
            $ctx['cameraData'],
            $ctx['leadSensorData'],
            $ctx['airQualityCounts'],
            self::IMAGE_MARGIN,
            $y,
            self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN,
            $pages,
            $page
        );

        // Seismic table – full width
        $y = $this->ensureSpace($pages, $page, $y, 180);   // need ~180px
        $y += 20;
        $y = $this->drawImgStationTable(
            $page,
            'Seismic Stations',
            $ctx['seismicData'],
            $ctx['seismicCounts'],
            self::IMAGE_MARGIN,
            $y,
            self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN,
            $pages,
            $page
        );

        $pages[] = $page;

        // ---- Add page numbers to all pages ----
        $totalPages = count($pages);
        foreach ($pages as $i => $img) {
            $pageNum = $i + 1;
            $this->drawImgFooter(
                $img,
                self::IMAGE_MARGIN,
                self::IMAGE_WIDTH - 2 * self::IMAGE_MARGIN,
                self::IMAGE_HEIGHT - self::IMAGE_MARGIN,
                $ctx['generatedAt'],
                $pageNum,
                $totalPages
            );
        }

        return $pages;
    }

    /** Create a blank white portrait page */
    private function createBlankPage()
    {
        $img = imagecreatetruecolor(self::IMAGE_WIDTH, self::IMAGE_HEIGHT);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, self::IMAGE_WIDTH, self::IMAGE_HEIGHT, $white);
        return $img;
    }

    /**
     * If remaining space on current page is less than $needed, close the page
     * and start a new one. Returns the new $y (top margin on new page).
     */
    private function ensureSpace(array &$pages, &$page, int $y, int $needed): int
    {
        $available = self::IMAGE_HEIGHT - self::IMAGE_MARGIN - $y;
        if ($available >= $needed) {
            return $y;
        }

        // Just close the page without footer (footer will be added later)
        $pages[] = $page;

        // New page
        $page = $this->createBlankPage();
        return self::IMAGE_MARGIN + 20;
    }

    private function drawImgHeader($image, $generatedAt, string $generatedBy, int $x, int $width, int $y): int
    {
        $teal = [15, 118, 110];
        $gray = [136, 136, 136];
        $dark = [26, 26, 26];

        // Title
        $titleBaseline = $y + 28;
        $this->imgText($image, 'Environment Monitoring System Status Report', $x, $titleBaseline, 24, $teal, true);

        // Subtitle
        $subtitleBaseline = $titleBaseline + 22;
        $this->imgText($image, 'Developed by Uplink Integrated Solutions Inc.', $x, $subtitleBaseline, 13, $gray);

        // Left-aligned report meta
        $metaBaseline1 = $subtitleBaseline + 28;
        $this->imgText($image, 'Report Date/Time:', $x, $metaBaseline1, 14, $gray);
        $this->imgText($image, $generatedAt->format('F d, Y  h:i A'), $x + 175, $metaBaseline1, 14, $gray); // increased offset

        $metaBaseline2 = $metaBaseline1 + 22;
        $this->imgText($image, 'Generated By:', $x, $metaBaseline2, 14, $gray);
        $this->imgText($image, $generatedBy, $x + 175, $metaBaseline2, 14, $gray); // same offset

        // Teal divider
        $dividerY  = $metaBaseline2 + 18;
        $tealColor = imagecolorallocate($image, $teal[0], $teal[1], $teal[2]);
        imagefilledrectangle($image, $x, $dividerY, $x + $width, $dividerY + 3, $tealColor);

        return $dividerY + 3;
    }

    private function drawImgHardwareNetwork($image, array $ctx, int $x, int $width, int $y): int
    {
        $boxHeight = 190;
        $gutter    = 32;
        $halfWidth = (int) (($width - $gutter) / 2);
        $rightX    = $x + $halfWidth + $gutter;

        $this->drawImgBox($image, $x, $y, $halfWidth, $boxHeight);
        $this->drawImgBox($image, $rightX, $y, $halfWidth, $boxHeight);

        $labelColor = [119, 119, 119];
        $valueColor = [26, 26, 26];
        $pad        = 16;

        // Hardware box
        $rowY = $y + $pad + 12;
        $this->imgText($image, 'HARDWARE', $x + $pad, $rowY, 12, $labelColor, true);
        $rowY += 22;
        foreach ([
            ['Device Model', $ctx['deviceModel']],
            ['CPU Model', $ctx['cpuModel']],
            ['OS Version', $ctx['osVersion']],
            ['Memory', $ctx['memoryText']],
            ['Storage Type', $ctx['storageType']],
        ] as [$label, $value]) {
            $this->imgText($image, $label . ':', $x + $pad, $rowY, 13, $labelColor);
            $valueText = $this->imgTruncate((string) $value, $halfWidth - $pad - 170, 13);
            $this->imgText($image, $valueText, $x + $pad + 150, $rowY, 13, $valueColor);
            $rowY += 26;
        }

        // Network ports box
        $rowY = $y + $pad + 12;
        $this->imgText($image, 'NETWORK PORTS', $rightX + $pad, $rowY, 12, $labelColor, true);
        $rowY += 22;

        $ports = $ctx['networkPorts'];
        $shown = array_slice($ports, 0, self::IMAGE_MAX_PORT_ROWS);

        foreach ($shown as $port) {
            $active = $port['active'] ?? false;
            $ipCidr = $port['ip_cidr'] ?? null;
            $status = $active && $ipCidr ? 'online' : ($active ? 'idle' : 'offline');
            $label  = $active && $ipCidr ? 'Up' : ($active ? 'Up (No IP)' : 'Down');

            $this->imgText($image, (string) ($port['name'] ?? '—'), $rightX + $pad, $rowY, 13, $valueColor, true);
            $this->drawImgStatusBadge($image, $rightX + $pad + 90, $rowY - 14, $label, $status, 18);

            $detail     = trim(($ipCidr ?? '—') . (!empty($port['speed']) ? ' · ' . $port['speed'] : ''));
            $detailText = $this->imgTruncate($detail, $halfWidth - $pad - 220, 12);
            $this->imgText($image, $detailText, $rightX + $pad + 220, $rowY, 12, $labelColor);

            $rowY += 26;
        }

        if (empty($shown)) {
            $this->imgText($image, 'No network interfaces detected', $rightX + $pad, $rowY, 13, $labelColor);
        } elseif (count($ports) > self::IMAGE_MAX_PORT_ROWS) {
            $this->imgText($image, '+' . (count($ports) - self::IMAGE_MAX_PORT_ROWS) . ' more not shown', $rightX + $pad, $rowY, 11, $labelColor);
        }

        return $y + $boxHeight;
    }

    private function drawImgBox($image, int $x, int $y, int $width, int $height): void
    {
        $bg     = imagecolorallocate($image, 245, 247, 247);
        $border = imagecolorallocate($image, 221, 221, 221);
        imagefilledrectangle($image, $x, $y, $x + $width, $y + $height, $bg);
        imagerectangle($image, $x, $y, $x + $width, $y + $height, $border);
    }

    private function drawImgSectionTitle($image, string $title, int $x, int $width, int $y): int
    {
        $teal     = [15, 118, 110];
        $baseline = $y + 20;
        $this->imgText($image, $title, $x, $baseline, 17, $teal, true);

        $lineY  = $baseline + 8;
        $border = imagecolorallocate($image, 204, 204, 204);
        imageline($image, $x, $lineY, $x + $width, $lineY, $border);

        return $lineY + 10;
    }

    /**
     * Draws a bordered table: a teal header row (white uppercase labels)
     * then zebra-striped data rows — the raster equivalent of the PDF's
     * table.data-table. $columns items: ['label' => ..., 'width' => px,
     * 'align' => 'left'|'right'|'center']. $rows items are plain arrays
     * of cell values in column order; a cell may instead be
     * ['badge' => true, 'label' => ..., 'status' => ...] to render a
     * colored status pill. Returns the y position just below the table.
     */
    private function drawImgTable($image, int $x, int $y, int $width, array $columns, array $rows, int $rowHeight = 32): int
    {
        $tableTop  = $y;
        $teal      = imagecolorallocate($image, 15, 118, 110);
        $border    = imagecolorallocate($image, 229, 229, 229);
        $zebra     = imagecolorallocate($image, 250, 250, 250);
        $textColor = [26, 26, 26];

        imagefilledrectangle($image, $x, $y, $x + $width, $y + $rowHeight, $teal);
        $colX = $x;
        foreach ($columns as $col) {
            $labelX = $this->imgColumnX($colX, $col);
            $this->imgText($image, strtoupper($col['label']), $labelX, $y + intdiv($rowHeight, 2) + 5, 11.5, [255, 255, 255], true, $col['align'] ?? 'left');
            $colX += $col['width'];
        }
        $y += $rowHeight;

        foreach ($rows as $i => $row) {
            if ($i % 2 === 1) {
                imagefilledrectangle($image, $x, $y, $x + $width, $y + $rowHeight, $zebra);
            }
            $colX = $x;
            foreach ($columns as $ci => $col) {
                $cell   = $row[$ci] ?? '';
                $labelX = $this->imgColumnX($colX, $col);
                if (is_array($cell) && ($cell['badge'] ?? false)) {
                    $this->drawImgStatusBadge($image, $colX + 10, $y + 4, $cell['label'], $cell['status'], $rowHeight - 8);
                } else {
                    $text = $this->imgTruncate((string) $cell, $col['width'] - 20, 12);
                    $this->imgText($image, $text, $labelX, $y + intdiv($rowHeight, 2) + 4, 12, $textColor, false, $col['align'] ?? 'left');
                }
                $colX += $col['width'];
            }
            $y += $rowHeight;
            imageline($image, $x, $y, $x + $width, $y, $border);
        }

        imagerectangle($image, $x, $tableTop, $x + $width, $y, $border);

        return $y;
    }

    /**
     * Air Quality station table with a "Remarks" troubleshooting column.
     * Each AQ station is co-located with one Camera (linked via
     * Camera.location matching the station's name) and, where
     * configured, one Lead Sensor (linked via stations.lead_ip, same
     * join buildLeadSensorData() itself uses). Only stations with at
     * least one offline component are listed — a fully-online site has
     * nothing to report, same principle as the other tables.
     *
     * Remark wording follows this truth table (Camera, Lead, AQ — 1 =
     * online, 0 = offline):
     *   0 0 0  Check camera, Lead and AQ (Fiber or Power Problem)
     *   0 0 1  Check Camera and Lead
     *   0 1 0  Check camera and AQ
     *   0 1 1  check camera
     *   1 0 0  check Lead and AQ
     *   1 0 1  check Lead
     *   1 1 0  check AQ
     *   1 1 1  No Problem
     * generalized to sites missing a Camera or Lead Sensor entirely —
     * that leg is left out of both the check and the "all down" count
     * used for the "(Fiber or Power Problem)" note, since not every AQ
     * station has both co-located devices configured. "Idle" AQ status
     * is treated as online here (not a device fault the way offline is).
     */
    private function drawImgAirQualityStationTable(&$image, $airQualityData, $cameraData, $leadSensorData, array $counts, int $x, int $y, int $width, array &$pages, &$page): int
    {
        $heading = 'Air Quality Stations (' . $counts['online'] . ' online / ' . $airQualityData->count() . ' total)';
        $rowHeight = 32;
        $headerHeight = 32;

        if ($airQualityData->count() === 0) {
            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);
            $placeholderRows = [
                ['—', 'No stations available', ['badge' => true, 'label' => 'N/A', 'status' => 'unknown']]
            ];
            $y = $this->drawImgTable($image, $x, $y, $width, $this->airQualityRemarksColumns($width), $placeholderRows, $rowHeight);
            return $y;
        }

        // Camera site status, keyed by normalized location (matches the
        // AQ station's name). If several cameras share a location, that
        // leg only reads "online" when every camera there is online.
        $camerasByLocation = [];
        foreach ($cameraData as $cam) {
            $key = mb_strtolower(trim((string) $cam->location));
            if ($key === '') {
                continue;
            }
            $camerasByLocation[$key][] = $cam->status;
        }

        // Lead Sensor status, keyed by station_mn — the exact join key
        // buildLeadSensorData() itself is built from.
        $leadByStationMn = $leadSensorData->keyBy('station_mn');

        $problemRows = [];
        foreach ($airQualityData as $item) {
            // Order matters here: Camera, Lead, AQ — matches the order
            // used in the "Check X, Y and Z" wording above.
            $components = [];

            $camKey = mb_strtolower(trim((string) $item->station));
            if (isset($camerasByLocation[$camKey])) {
                $components['Camera'] = in_array('offline', $camerasByLocation[$camKey], true) ? 'offline' : 'online';
            }

            $lead = $leadByStationMn->get($item->station_mn);
            if ($lead) {
                $components['Lead'] = $lead->status === 'offline' ? 'offline' : 'online';
            }

            $components['AQ'] = $item->status === 'offline' ? 'offline' : 'online';

            $offline = array_keys(array_filter($components, fn ($s) => $s === 'offline'));

            if (empty($offline)) {
                continue; // fully online site — nothing to report
            }

            $remark = 'Check ' . $this->joinWithAnd($offline);
            if (count($offline) === count($components) && count($components) > 1) {
                $remark .= ' (Fiber or Power Problem)';
            }

            // Badge severity reflects how much of the *site* is down, not
            // just the AQ station's own leg — a site whose camera is dead
            // but whose AQ station is fine is still a Warning, not Online.
            //   1 of 3 offline -> Warning
            //   2 of 3 offline -> Critical
            //   all offline    -> Offline
            // Generalized for sites missing a Camera and/or Lead Sensor:
            // "all" means every component actually configured at that site,
            // so an AQ-only site that's down reads Offline (not Warning).
            $offlineCount   = count($offline);
            $componentCount = count($components);

            if ($offlineCount >= $componentCount) {
                $severityLabel = 'Offline';
                $severityKey   = 'offline';
            } elseif ($offlineCount >= 2) {
                $severityLabel = 'Critical';
                $severityKey   = 'critical';
            } else {
                $severityLabel = 'Warning';
                $severityKey   = 'warning';
            }

            $problemRows[] = [
                (string) $item->station,
                $remark,
                ['badge' => true, 'label' => $severityLabel, 'status' => $severityKey],
            ];
        }

        $totalRows = count($problemRows);

        if ($totalRows === 0) {
            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);
            $y = $this->drawImgTable($image, $x, $y, $width, $this->airQualityRemarksColumns($width), [
                ['—', 'All stations, cameras and lead sensors online — nothing to report', ['badge' => true, 'label' => 'Online', 'status' => 'online']],
            ], $rowHeight);
            return $y;
        }

        $start = 0;
        while ($start < $totalRows) {
            $needed = $headerHeight + $rowHeight + 10;
            $y = $this->ensureSpace($pages, $page, $y, $needed);
            $image = $page;

            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);

            $available = self::IMAGE_HEIGHT - self::IMAGE_MARGIN - $y - 30;
            $rowsPerPage = max(1, intdiv($available, $rowHeight + 2));

            $chunk = array_slice($problemRows, $start, $rowsPerPage);
            $y = $this->drawImgTable($image, $x, $y, $width, $this->airQualityRemarksColumns($width), $chunk, $rowHeight);

            $start += $rowsPerPage;

            if ($start < $totalRows) {
                $y += 20;
            }
        }

        return $y;
    }

    private function airQualityRemarksColumns(int $width): array
    {
        [$stationW, $remarksW, $statusW] = $this->imgColumnWidths($width, [0.26, 0.54, 0.20]);
        return [
            ['label' => 'Station', 'width' => $stationW],
            ['label' => 'Remarks', 'width' => $remarksW],
            ['label' => 'Status',  'width' => $statusW, 'align' => 'center'],
        ];
    }

    private function joinWithAnd(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);
        return implode(', ', $items) . ' and ' . $last;
    }

    private function drawImgStationTable(&$image, string $title, $data, array $counts, int $x, int $y, int $width, array &$pages, &$page): int
    {
        $heading = $title . ' (' . $counts['online'] . ' online / ' . $data->count() . ' total)';
        $rowHeight = 32;
        $headerHeight = 32; // from drawImgTable header row

        if ($data->count() === 0) {
            // Draw a single placeholder row
            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);
            $placeholderRows = [
                ['—', 'No stations available', '', '', ['badge' => true, 'label' => 'N/A', 'status' => 'unknown']]
            ];
            $y = $this->drawImgTable($image, $x, $y, $width, $this->stationTableColumns($width), $placeholderRows, $rowHeight);
            return $y;
        }

        // The image report only has room to call out problems, so only
        // offline stations get a row here — online/idle stations are
        // already covered by the heading's "$x online / $y total" count
        // and the pie chart above, and repeating every already-healthy
        // station just pushes offline stations further down (or onto
        // another page the Telegram digest never sends — see
        // buildReportImageJpeg()).
        $offlineData = $data->filter(fn ($item) => $item->status === 'offline')->values();
        $totalRows = $offlineData->count();

        if ($totalRows === 0) {
            // Nothing offline — one confirmation line instead of a full
            // table of stations that are all fine.
            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);
            $y = $this->drawImgTable($image, $x, $y, $width, $this->stationTableColumns($width), [
                ['—', 'All stations online — nothing to report', '', '', ['badge' => true, 'label' => 'Online', 'status' => 'online']],
            ], $rowHeight);
            return $y;
        }

        // We'll paginate the offline stations. Start with current page.
        $start = 0;
        // We'll reuse the same page reference, but may start new pages.
        while ($start < $totalRows) {
            // Ensure we have at least room for header + one row + some padding
            $needed = $headerHeight + $rowHeight + 10;
            $y = $this->ensureSpace($pages, $page, $y, $needed);
            $image = $page; // update image reference to current page

            // Draw the section title (only on the first page of this table or on continuation pages)
            $y = $this->drawImgSectionTitle($image, $heading, $x, $width, $y);

            // Calculate how many rows fit on this page
            $available = self::IMAGE_HEIGHT - self::IMAGE_MARGIN - $y - 30; // leave room for footer
            $rowsPerPage = max(1, intdiv($available, $rowHeight + 2));

            // Slice the offline-only data
            $chunk = $offlineData->slice($start, $rowsPerPage);
            $rows = [];
            foreach ($chunk as $i => $item) {
                $rows[] = [
                    $start + $i + 1,
                    (string) $item->station,
                    number_format($item->total),
                    $item->latest_at ? \Carbon\Carbon::parse($item->latest_at)->format('Y-m-d H:i') : '—',
                    ['badge' => true, 'label' => ucfirst($item->status), 'status' => $item->status],
                ];
            }

            // Draw the table for this chunk
            $y = $this->drawImgTable($image, $x, $y, $width, $this->stationTableColumns($width), $rows, $rowHeight);

            // Move to next chunk
            $start += $rowsPerPage;

            // If there are more rows, add a small gap before the next page
            if ($start < $totalRows) {
                $y += 20;
            }
        }

        return $y;
    }

    /**
     * Helper to define station table columns (used by both drawImgStationTable and potentially other places)
     */
    private function stationTableColumns(int $width): array
    {
        [$noW, $stationW, $totalW, $latestW, $statusW] = $this->imgColumnWidths($width, [0.06, 0.36, 0.16, 0.24, 0.18]);
        return [
            ['label' => 'No.',     'width' => $noW, 'align' => 'center'],
            ['label' => 'Station', 'width' => $stationW],
            ['label' => 'Total',   'width' => $totalW, 'align' => 'right'],
            ['label' => 'Latest',  'width' => $latestW],
            ['label' => 'Status',  'width' => $statusW,  'align' => 'center'], 
        ];
    }

    private function drawImgFooter($image, int $x, int $width, int $baselineBottom, $generatedAt, int $pageNum = 1, int $totalPages = 1): void
    {
        $gray  = [136, 136, 136];
        $line1 = 'This report reflects station status at the time it was generated and may not match a subsequently refreshed dashboard.';
        $line2 = '© ' . $generatedAt->format('Y') . ' Uplink Integrated Solutions Inc. All rights reserved.';
        $line3 = "Page {$pageNum} of {$totalPages}";

        $this->imgText($image, $line1, $x + intdiv($width, 2), $baselineBottom - 32, 10.5, $gray, false, 'center');
        $this->imgText($image, $line2, $x + intdiv($width, 2), $baselineBottom - 16, 10.5, $gray, false, 'center');
        $this->imgText($image, $line3, $x + intdiv($width, 2), $baselineBottom,      10.5, $gray, false, 'center');
    }

    private function drawImgStatusBadge($image, int $x, int $y, string $label, string $status, int $height): void
    {
        [$r, $g, $b] = $this->statusRgb($status);
        $bg          = imagecolorallocate($image, $r, $g, $b);
        $labelUpper  = strtoupper($label);
        $badgeWidth  = (int) ($this->imgTextWidth($labelUpper, 10, true) + 16);

        imagefilledrectangle($image, $x, $y, $x + $badgeWidth, $y + $height, $bg);
        $this->imgText($image, $labelUpper, $x + 8, $y + $height - 6, 10, [255, 255, 255], true);
    }

    /**
     * Lays out N status pies evenly across $width, one per category —
     * the same online/idle/offline breakdown as the live dashboard's
     * doughnut cards (Air Quality / Seismic / Camera / Lead Sensor),
     * rendered into the static report image.
     *
     * @param array<int, array{label: string, counts: array}> $items
     */
    private function drawImgStatusPieRow($image, array $items, int $x, int $width, int $y): int
    {
        $radius    = 55;
        $count     = max(count($items), 1);
        $slotWidth = intdiv($width, $count);

        foreach ($items as $i => $item) {
            $cx = $x + ($i * $slotWidth) + intdiv($slotWidth, 2);
            $cy = $y + $radius;
            $this->drawImgStatusPie($image, $cx, $cy, $radius, $item['counts'], $item['label']);
        }

        return $y + ($radius * 2) + 45; // room for the two caption lines below each pie
    }

    /**
     * Draws one donut-style status pie centered at ($cx, $cy) with a
     * caption below it. Colors and the ~72% cutout deliberately match
     * makeStatusChart()/updateStatusChart()'s Chart.js doughnuts in
     * index.blade.php (not statusRgb()'s green/amber/red, which is used
     * for table badges elsewhere in this report) so the report visually
     * matches what's on the live dashboard.
     */
    private function drawImgStatusPie($image, int $cx, int $cy, int $radius, array $counts, string $label): void
    {
        $online  = $counts['online']  ?? 0;
        $idle    = $counts['idle']    ?? 0;
        $offline = $counts['offline'] ?? 0;
        $total   = $online + $idle + $offline;

        $colors = [
            'online'  => [45, 212, 191],  // #2DD4BF
            'idle'    => [251, 191, 36],  // #FBBF24
            'offline' => [248, 113, 113], // #F87171
            'empty'   => [251, 191, 36],  // matches the "No Stations" amber slice
        ];

        $diameter = $radius * 2;

        if ($total === 0) {
            [$r, $g, $b] = $colors['empty'];
            $slice = imagecolorallocate($image, $r, $g, $b);
            imagefilledellipse($image, $cx, $cy, $diameter, $diameter, $slice);
        } else {
            $segments = [
                ['value' => $online,  'color' => $colors['online']],
                ['value' => $idle,    'color' => $colors['idle']],
                ['value' => $offline, 'color' => $colors['offline']],
            ];

            $startAngle = 0.0;
            foreach ($segments as $segment) {
                if ($segment['value'] <= 0) {
                    continue;
                }

                $sweep    = ($segment['value'] / $total) * 360;
                $endAngle = $startAngle + $sweep;

                [$r, $g, $b] = $segment['color'];
                $slice = imagecolorallocate($image, $r, $g, $b);

                // GD angles: 0° = 3 o'clock, clockwise. Offset -90° so
                // the first slice starts at 12 o'clock, matching
                // Chart.js's default doughnut rotation. Round only at
                // the point of the imagefilledarc() call (which needs
                // ints) so rounding error doesn't accumulate slice to
                // slice and leave a visible gap or overlap at the end.
                imagefilledarc(
                    $image, $cx, $cy, $diameter, $diameter,
                    (int) round($startAngle - 90), (int) round($endAngle - 90),
                    $slice, IMG_ARC_PIE
                );

                $startAngle = $endAngle;
            }
        }

        // Punch a white circle in the middle for the doughnut "cutout"
        // look (Chart.js's makeStatusChart uses cutout: '72%').
        $cutoutRadius = (int) round($radius * 0.72);
        $white = imagecolorallocate($image, 255, 255, 255);
        imagefilledellipse($image, $cx, $cy, $cutoutRadius * 2, $cutoutRadius * 2, $white);

        $centerText = $total > 0 ? round(($online / $total) * 100) . '%' : '—';
        $this->imgText($image, $centerText, $cx, $cy + 5, 14, [26, 26, 26], true, 'center');

        $this->imgText($image, $label, $cx, $cy + $radius + 22, 12.5, [26, 26, 26], true, 'center');
        $this->imgText($image, "{$online}/{$total} Online", $cx, $cy + $radius + 37, 10.5, [119, 119, 119], false, 'center');
    }

    private function statusRgb(string $status): array
    {
        return match ($status) {
            'online', 'good'       => [22, 163, 74],
            'idle', 'warning'      => [217, 119, 6],
            'offline'              => [220, 38, 38],
            'critical'             => [153, 27, 27],
            default                => [107, 114, 128],
        };
    }

    /**
     * >=100 good / >=81 warning / else critical bands as $systemStatusClass
     * in reports/system-status.blade.php — used ONLY for uptime %, where
     * high = good. Do not use this for storage; see percentStatusKey's
     * doc comment and storageStatusKey below.
     */
    private function percentStatusKey(?float $percent): string
    {
        if ($percent === null) return 'warning';
        if ($percent >= 100)   return 'good';
        if ($percent >= 81)    return 'warning';
        return 'critical';
    }

    private function percentStatusLabel(?float $percent): string
    {
        if ($percent === null) return 'N/A';
        return match ($this->percentStatusKey($percent)) {
            'good'    => 'Good',
            'warning' => 'Warning',
            default   => 'Critical',
        };
    }

    /**
     * Storage free-space % bands, mirroring $storageStatusClass in
     * reports/system-status.blade.php: 0-10% free = critical, 11-20%
     * free = warning, 21-100% free = good. $percent here is % FREE
     * (see buildReportContext()'s storagePercent, which already inverts
     * buildSystemHealth()'s % used before handing it off).
     */
    private function storageStatusKey(?float $percent): string
    {
        if ($percent === null) return 'warning';
        if ($percent <= 10)    return 'critical';
        if ($percent <= 20)    return 'warning';
        return 'good';
    }

    private function storageStatusLabel(?float $percent): string
    {
        if ($percent === null) return 'N/A';
        return match ($this->storageStatusKey($percent)) {
            'good'    => 'Good',
            'warning' => 'Warning',
            default   => 'Critical',
        };
    }

    /**
     * CPU/memory usage % bands (high = bad) — same 85/60 split as the
     * live dashboard's $barColor closure in buildSystemHealth(), just
     * expressed as good/warning/critical instead of Tailwind classes so
     * Telegram alerts read the same "is this bad?" signal the dashboard
     * shows in red/amber/green.
     */
    private function usageStatusKey(float $percent): string
    {
        if ($percent >= 85) return 'critical';
        if ($percent >= 60) return 'warning';
        return 'good';
    }

    private function usageStatusLabel(float $percent): string
    {
        return match ($this->usageStatusKey($percent)) {
            'good'    => 'Good',
            'warning' => 'Warning',
            default   => 'Critical',
        };
    }

    /**
     * Same true/false/null -> Online/Offline/Unknown bands as
     * $serviceStatusClass in reports/system-status.blade.php (used for
     * MQTT/database/EMS and the uptime row).
     */
    private function boolStatusKey(?bool $isUp): string
    {
        if ($isUp === null) return 'idle';
        return $isUp ? 'online' : 'offline';
    }

    private function boolStatusLabel(?bool $isUp): string
    {
        if ($isUp === null) return 'Unknown';
        return $isUp ? 'Online' : 'Offline';
    }

    /**
     * Splits $totalWidth across columns by proportion (each 0-1, summing
     * to 1.0). The last column absorbs whatever rounding left over so
     * columns always sum to exactly $totalWidth — no 1-2px gap or overlap
     * at the right edge of a table.
     */
    private function imgColumnWidths(int $totalWidth, array $proportions): array
    {
        $widths    = [];
        $used      = 0;
        $lastIndex = count($proportions) - 1;

        foreach ($proportions as $i => $proportion) {
            if ($i === $lastIndex) {
                $widths[] = $totalWidth - $used;
            } else {
                $w = (int) round($totalWidth * $proportion);
                $widths[] = $w;
                $used += $w;
            }
        }

        return $widths;
    }

    private function imgColumnX(int $colX, array $col): int
    {
        return match ($col['align'] ?? 'left') {
            'right'  => $colX + $col['width'] - 10,
            'center' => $colX + intdiv($col['width'], 2),
            default  => $colX + 10,
        };
    }

    /**
     * Locates the DejaVu Sans TTF this app already ships as a dompdf
     * dependency (see reports/system-status.blade.php's "DejaVu Sans"
     * font-family) so the JPEG export can use real, antialiased text
     * without needing a new font file or package.
     */
    private function fontPath(bool $bold = false): ?string
    {
        $direct = $bold
            ? base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf')
            : base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');

        if (is_readable($direct)) {
            return $direct;
        }

        // Filename has varied slightly across dompdf versions
        // (DejaVuSans-Bold.ttf vs DejaVuSansBold.ttf) — fall back to a
        // glob match rather than hardcoding one exact name.
        $fontsDir = base_path('vendor/dompdf/dompdf/lib/fonts');
        if (is_dir($fontsDir)) {
            $pattern = $bold ? '/DejaVuSans*Bold*.ttf' : '/DejaVuSans.ttf';
            $matches = glob($fontsDir . $pattern);
            if (!empty($matches)) {
                return $matches[0];
            }
        }

        return null;
    }

    /**
     * Draws $text with its origin at ($x, $y). $y is the text baseline
     * (TTF convention), not the top of the glyphs. Falls back to GD's
     * built-in bitmap font if the DejaVu TTF can't be found, so a missing
     * font file degrades the image rather than failing the whole export.
     */
    private function imgText($image, string $text, int $x, int $y, float $size, array $rgb, bool $bold = false, string $align = 'left'): void
    {
        $color = imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]);
        $font  = $this->fontPath($bold);

        if ($font) {
            $width = $this->imgTextWidth($text, $size, $bold);
            $drawX = match ($align) {
                'right'  => $x - $width,
                'center' => $x - ($width / 2),
                default  => $x,
            };
            imagettftext($image, $size, 0, (int) round($drawX), $y, $color, $font, $text);
            return;
        }

        $gdFont = 5; // largest of GD's built-in bitmap fonts
        $width  = imagefontwidth($gdFont) * strlen($text);
        $drawX  = match ($align) {
            'right'  => $x - $width,
            'center' => $x - ($width / 2),
            default  => $x,
        };
        imagestring($image, $gdFont, (int) round($drawX), $y - imagefontheight($gdFont), $text, $color);
    }

    private function imgTextWidth(string $text, float $size, bool $bold = false): float
    {
        $font = $this->fontPath($bold);
        if ($font) {
            $bbox = imagettfbbox($size, 0, $font, $text);
            return $bbox[2] - $bbox[0];
        }

        return (float) (imagefontwidth(5) * strlen($text));
    }

    /**
     * Shrinks $text with a trailing ellipsis until it fits $maxWidth,
     * binary-searching the cut point rather than trimming char-by-char —
     * this runs per-cell on every table row, so it needs to stay cheap.
     */
    private function imgTruncate(string $text, float $maxWidth, float $size, bool $bold = false): string
    {
        if ($maxWidth <= 0 || $this->imgTextWidth($text, $size, $bold) <= $maxWidth) {
            return $text;
        }

        $ellipsis = '…';
        $lo    = 0;
        $hi    = mb_strlen($text);
        $best  = $ellipsis;

        while ($lo <= $hi) {
            $mid       = intdiv($lo + $hi, 2);
            $candidate = mb_substr($text, 0, $mid) . $ellipsis;
            if ($this->imgTextWidth($candidate, $size, $bold) <= $maxWidth) {
                $best = $candidate;
                $lo   = $mid + 1;
            } else {
                $hi = $mid - 1;
            }
        }

        return $best;
    }
}
