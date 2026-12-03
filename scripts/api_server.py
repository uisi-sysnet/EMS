#!/usr/bin/env python3
"""
Monitoring API Server
Serves REST endpoints for both the Air Quality and Seismic monitoring systems.
This process does NOT ingest data itself — it only reads what
air_quality_ingest.py and seismic_mqtt.py have already written.
"""

import logging
import os
import hashlib
import ipaddress
import random
import threading
import time
from collections import deque
from datetime import datetime, timezone
from zoneinfo import ZoneInfo
from pathlib import Path

import psycopg2
import psycopg2.errors  # UndefinedTable in the water level endpoints
from log_throttle import throttled
from psycopg2 import pool
from psycopg2.extras import RealDictCursor

import uvicorn
from fastapi import FastAPI, Depends, HTTPException, Security, Request, Query, Path as ApiPath
from fastapi.responses import JSONResponse
from fastapi.security import APIKeyHeader
from dotenv import load_dotenv
from pydantic import BaseModel, Field
from typing import Any, List, Optional, Dict

# ==========================================================
# STANDARD VALIDATION ERROR SCHEMA (shown on every endpoint's docs)
# ==========================================================
class ValidationErrorDetail(BaseModel):
    loc: List[Any]
    msg: str
    type: str
    input: Optional[Any] = None
    ctx: Optional[Dict[str, Any]] = None

class HTTPValidationError(BaseModel):
    detail: List[ValidationErrorDetail]

VALIDATION_RESPONSES: Dict[int, Any] = {
    422: {"model": HTTPValidationError, "description": "Validation Error"},
}


# ==========================================================
# STANDARD ERROR SCHEMAS FOR AUTH / NOT FOUND / SERVER ERRORS
# These match what FastAPI's HTTPException actually returns:
# a plain {"detail": "<message>"} string, not the validation list shape above.
# ==========================================================
class HTTPError(BaseModel):
    detail: str
    
SERVER_ERROR_RESPONSES: Dict[int, Any] = {
    400: {
        "model": HTTPError,
        "description": "Bad Request (e.g. invalid query parameters)",
        "content": {
            "application/json": {
                "example": {"detail": "Bad Request"}
            }
        },
    },
}

AUTH_RESPONSES: Dict[int, Any] = {
    403: {
        "model": HTTPError,
        "description": "Missing or invalid API key",
        "content": {
            "application/json": {
                "example": {"detail": "Unauthorized request: Invalid API Token"}
            }
        },
    },
}

NOT_FOUND_RESPONSES: Dict[int, Any] = {
    404: {
        "model": HTTPError,
        "description": "Station not found",
        "content": {
            "application/json": {
                "example": {"detail": "Station Identifier not found in database records."}
            }
        },
    },
}

SERVER_ERROR_RESPONSES: Dict[int, Any] = {
    500: {
        "model": HTTPError,
        "description": "Internal server error (e.g. database unreachable)",
        "content": {
            "application/json": {
                "example": {"detail": "Internal Server Error"}
            }
        },
    },
}



# Combined response sets, ready to drop into any @app.get(..., responses=...)
AUTHED_RESPONSES: Dict[int, Any] = {**VALIDATION_RESPONSES, **AUTH_RESPONSES, **SERVER_ERROR_RESPONSES}
AUTHED_LOOKUP_RESPONSES: Dict[int, Any] = {**AUTHED_RESPONSES, **NOT_FOUND_RESPONSES}


# ==========================================================
# SUCCESS RESPONSE SCHEMAS (200) — shown as "Example Value" / "Schema"
# in the docs for every endpoint, instead of a generic "string".
# ==========================================================

# ---- Air Quality ----
class AQLocation(BaseModel):
    latitude: Optional[float] = Field(None, examples=[14.5995])
    longitude: Optional[float] = Field(None, examples=[120.9842])

class AQWeather(BaseModel):
    temperature: Optional[float] = Field(None, examples=[29.4])
    humidity: Optional[float] = Field(None, examples=[68.2])
    pressure: Optional[float] = Field(None, examples=[101.3])
    rain: Optional[float] = Field(None, examples=[0.0])
    wind_speed: Optional[float] = Field(None, examples=[2.1])
    wind_direction: Optional[float] = Field(None, examples=[180.0])
    noise: Optional[float] = Field(None, examples=[62.5])

class AQPollutants(BaseModel):
    pm2_5: Optional[float] = Field(None, examples=[18.3])
    pm10: Optional[float] = Field(None, examples=[32.7])
    tsp: Optional[float] = Field(None, examples=[45.1])
    co: Optional[float] = Field(None, examples=[0.6])
    so2: Optional[float] = Field(None, examples=[5.2])
    no2: Optional[float] = Field(None, examples=[21.4])
    o3: Optional[float] = Field(None, examples=[38.9])
    pb: Optional[float] = Field(None, examples=[0.02])
    pb_temp: Optional[float] = Field(None, examples=[27.8])
    estimated: bool = Field(
        False,
        description="TEMPORARY: true if pm2_5/pm10/tsp/no2 were backfilled from another "
                    "station (see estimated_source) because this station has no live reading, "
                    "rather than measured by this station's own sensors.",
    )
    estimated_source: Optional[str] = Field(
        None, examples=["4101025U122011"],
        description="station_mn the estimated values were derived from, when estimated=true.",
    )

class AQStation(BaseModel):
    station_mn: str = Field(..., examples=["4101025U122041"])
    friendly_name: Optional[str] = Field(None, examples=["AQM001"])
    location: AQLocation
    status: str = Field(..., examples=["online"], description="'online' if last reading was under 15 minutes ago, else 'offline'.")
    last_update: Optional[str] = Field(None, examples=["2026-07-10T09:15:32.123Z"])
    weather: AQWeather
    pollutants: AQPollutants
    maintenance: bool = Field(False, description="True while the station is switched to maintenance on the dashboard; its readings are not being saved.")

class AQStationsLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    total_stations: int = Field(..., examples=[2])
    stations: List[AQStation]

class AQStationLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    station: AQStation

class AQAnalyticsRow(BaseModel):
    station_mn: str = Field(..., examples=["4101025U122041"])
    station_name: Optional[str] = Field(None, examples=["AQM001"])
    temperature: Optional[float] = Field(None, examples=[28.9])
    humidity: Optional[float] = Field(None, examples=[70.1])
    air_pressure: Optional[float] = Field(None, examples=[101.2])
    rain: Optional[float] = Field(None, examples=[0.4])
    wind_speed: Optional[float] = Field(None, examples=[2.3])
    wind_direction: Optional[float] = Field(None, examples=[175.0])
    noise: Optional[float] = Field(None, examples=[60.8])
    pm25: Optional[float] = Field(None, examples=[19.1])
    pm10: Optional[float] = Field(None, examples=[33.4])
    tsp: Optional[float] = Field(None, examples=[46.0])
    carbon_monoxide: Optional[float] = Field(None, examples=[0.58])
    sulfur_dioxide: Optional[float] = Field(None, examples=[5.0])
    nitrogen_dioxide: Optional[float] = Field(None, examples=[20.7])
    ozone: Optional[float] = Field(None, examples=[37.2])
    lead: Optional[float] = Field(None, examples=[0.019])
    lead_temperature: Optional[float] = Field(None, examples=[27.5])

class AQAnalytics1dResponse(BaseModel):
    range: str = Field(..., examples=["24_hours_aggregated_average"])
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    results: List[AQAnalyticsRow]

class AQDailyAnalyticsRow(AQAnalyticsRow):
    summary_date: Optional[str] = Field(None, examples=["2026-07-09"])

class AQAnalyticsDailyResponse(BaseModel):
    range: str = Field(..., examples=["7_days_daily_averages"])
    results: List[AQDailyAnalyticsRow]

class AQStationInfo(BaseModel):
    station_mn: str = Field(..., examples=["4101025U122041"])
    station_name: Optional[str] = Field(None, examples=["AQM001"])
    latitude: Optional[float] = Field(None, examples=[14.5995])
    longitude: Optional[float] = Field(None, examples=[120.9842])
    updated_at: Optional[str] = Field(None, examples=["2026-07-10T08:00:00.000Z"])
    maintenance: bool = Field(False, description="True while the station is switched to maintenance on the dashboard; its readings are not being saved.")

class AQStationsListResponse(BaseModel):
    total_registered: int = Field(..., examples=[2])
    stations: List[AQStationInfo]


# ---- Seismic ----
class SeismicLocation(BaseModel):
    latitude: Optional[float] = Field(None, examples=[14.5995])
    longitude: Optional[float] = Field(None, examples=[120.9842])
    elevation_m: Optional[float] = Field(None, examples=[12.5])

class SeismicVector(BaseModel):
    x: Optional[float] = Field(None, examples=[0.0021])
    y: Optional[float] = Field(None, examples=[-0.0013])
    z: Optional[float] = Field(None, examples=[0.0042])

class SeismicGraph(BaseModel):
    x: Optional[float] = Field(None, examples=[0.0021])
    y: Optional[float] = Field(None, examples=[-0.0013])
    z: Optional[float] = Field(None, examples=[0.0042])
    scale: Optional[str] = Field(None, examples=["1:100"])
    center: Optional[float] = Field(None, examples=[0.0])

class SeismicStation(BaseModel):
    station_id: str = Field(..., examples=["STN-001"])
    friendly_name: Optional[str] = Field(None, examples=["Pacific Ridge Station"])
    location: SeismicLocation
    status: str = Field(..., examples=["online"], description="'online' if last reading was under 5 minutes ago, else 'offline'.")
    last_update: Optional[str] = Field(None, examples=["2026-07-10T09:15:32.123Z"])
    acceleration: SeismicVector
    velocity: SeismicVector
    displacement: SeismicVector
    graph: SeismicGraph
    pga: Optional[float] = Field(None, examples=[0.031])
    peis: Optional[int] = Field(None, examples=[2])
    maintenance: bool = Field(False, description="True while the station is switched to maintenance on the dashboard; its readings are not being saved.")

class SeismicStationsLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    total_stations: int = Field(..., examples=[1])
    stations: List[SeismicStation]

class SeismicStationLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    station: SeismicStation

class SeismicReading(BaseModel):
    time: str = Field(..., examples=["2026-07-10T09:00:00.000Z"])
    acc_x: Optional[float] = Field(None, examples=[0.0021])
    acc_y: Optional[float] = Field(None, examples=[-0.0013])
    acc_z: Optional[float] = Field(None, examples=[0.0042])
    vel_x: Optional[float] = Field(None, examples=[0.0008])
    vel_y: Optional[float] = Field(None, examples=[-0.0004])
    vel_z: Optional[float] = Field(None, examples=[0.0011])
    disp_x: Optional[float] = Field(None, examples=[0.0002])
    disp_y: Optional[float] = Field(None, examples=[-0.0001])
    disp_z: Optional[float] = Field(None, examples=[0.0003])
    pga: Optional[float] = Field(None, examples=[0.031])
    peis: Optional[int] = Field(None, examples=[2])

class SeismicHistoryResponse(BaseModel):
    station_id: str = Field(..., examples=["STN-001"])
    hours: int = Field(..., examples=[1])
    readings: List[SeismicReading]

class SeismicEvent(BaseModel):
    time: str = Field(..., examples=["2026-07-10T09:00:00.000Z"])
    station_id: str = Field(..., examples=["STN-001"])
    station_name: Optional[str] = Field(None, examples=["Pacific Ridge Station"])
    latitude: Optional[float] = Field(None, examples=[14.5995])
    longitude: Optional[float] = Field(None, examples=[120.9842])
    pga: Optional[float] = Field(None, examples=[0.058])
    peis: Optional[int] = Field(None, examples=[3])

class SeismicEventsResponse(BaseModel):
    min_peis: int = Field(..., examples=[1])
    hours: int = Field(..., examples=[24])
    total_events: int = Field(..., examples=[1])
    events: List[SeismicEvent]

class SeismicStationGraph(BaseModel):
    station_id: str = Field(..., examples=["STN-001"])
    friendly_name: Optional[str] = Field(None, examples=["Pacific Ridge Station"])
    status: str = Field(..., examples=["online"], description="'online' if last reading was under 5 minutes ago, else 'offline'.")
    last_update: Optional[str] = Field(None, examples=["2026-07-10T09:15:32.123Z"])
    graph: SeismicGraph
    maintenance: bool = Field(False, description="True while the station is switched to maintenance on the dashboard; its readings are not being saved.")

class SeismicGraphAllResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    total_stations: int = Field(..., examples=[1])
    stations: List[SeismicStationGraph]

class SeismicStationGraphResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    station: SeismicStationGraph


# ---- Water level ----
class WaterLevelLocation(BaseModel):
    name: Optional[str] = Field(None, examples=["Marikina River, Sto. Nino Bridge"])
    latitude: Optional[float] = Field(None, examples=[14.6335])
    longitude: Optional[float] = Field(None, examples=[121.0960])

class WaterLevelStation(BaseModel):
    station_mn: str = Field(..., examples=["WLS001"])
    station_name: Optional[str] = Field(None, examples=["Sto. Nino Bridge"])
    location: WaterLevelLocation
    status: str = Field(..., examples=["online"], description="'online' if it reported within its reporting interval + 2 minutes, 'idle' until it misses a second interval, else 'offline'.")
    report_interval_minutes: int = Field(..., examples=[15])
    last_update: Optional[str] = Field(None, examples=["2026-10-15T09:15:32.000+08:00"])
    water_level_m: Optional[float] = Field(None, examples=[2.35], description="Installation height minus measured distance. Null when the sensor got no echo or no installation height is set.")
    distance_m: Optional[float] = Field(None, examples=[3.15], description="Distance from the sensor down to the water. Null when the sensor got no echo.")
    installation_height_m: Optional[float] = Field(None, examples=[5.5], description="Sensor height above the river bed: (sensor to lowest bank point) + (bank to river bed). Null when not set.")
    battery_v: Optional[float] = Field(None, examples=[3.91])
    temperature_c: Optional[float] = Field(None, examples=[28.1])
    maintenance: bool = Field(False, description="True while the station is switched to maintenance on the dashboard; its readings are not being saved.")

class WaterLevelStationsLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-10-15T09:16:00.000+08:00"])
    total_stations: int = Field(..., examples=[9])
    stations: List[WaterLevelStation]

class WaterLevelStationLatestResponse(BaseModel):
    timestamp: str = Field(..., examples=["2026-10-15T09:16:00.000+08:00"])
    station: WaterLevelStation

class WaterLevelReading(BaseModel):
    recorded_at: str = Field(..., examples=["2026-10-15T09:15:32.000+08:00"])
    water_level_m: Optional[float] = Field(None, examples=[2.35])
    distance_m: Optional[float] = Field(None, examples=[3.15])
    battery_v: Optional[float] = Field(None, examples=[3.91])
    temperature_c: Optional[float] = Field(None, examples=[28.1])

class WaterLevelHistoryResponse(BaseModel):
    station_mn: str = Field(..., examples=["WLS001"])
    hours: int = Field(..., examples=[24])
    total_readings: int = Field(..., examples=[96])
    readings: List[WaterLevelReading]


# ---- System ----
class SubsystemStatus(BaseModel):
    air_quality_db_pool: str = Field(..., examples=["initialized"])
    seismic_db_pool: str = Field(..., examples=["initialized"])
    api_db_pool: str = Field(..., examples=["initialized"])
    water_level_db_pool: Optional[str] = Field(None, examples=["initialized"])

class SystemStatusResponse(BaseModel):
    status: str = Field(..., examples=["operational"])
    timestamp: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    subsystems: SubsystemStatus

class ServiceLogEntry(BaseModel):
    created_at: str = Field(..., examples=["2026-07-10T09:16:00.000Z"])
    service: str = Field(..., examples=["air_quality_ingest"])
    level: str = Field(..., examples=["INFO"])
    logger_name: Optional[str] = Field(None, examples=["air_quality_ingest"])
    thread_name: Optional[str] = Field(None, examples=["MainThread"])
    message: str = Field(..., examples=["Ingested air quality reading for station 4101025U122041"])

class ServiceLogsResponse(BaseModel):
    total: int = Field(..., examples=[42])
    logs: List[ServiceLogEntry]


# ==========================================================
# CONFIG
# ==========================================================
SCRIPT_DIR = Path(__file__).resolve().parent
load_dotenv(dotenv_path=SCRIPT_DIR / ".env")

API_PORT = int(os.getenv("API_PORT", 8443))
# nginx is the intended public entry point (see deploy.sh) — default to
# loopback-only so the API is unreachable unless something explicitly
# proxies to it. Override only if you really need direct external access
# without nginx in front (not recommended: the IP allowlist and API-key
# checks below both rely on requests arriving via nginx).
API_BIND_HOST = os.getenv("API_BIND_HOST", "127.0.0.1")

# Parse "token:label,token:label" into a dict — used only for the one-time
# migration into the api_keys table below; not read again after that.
def _parse_api_keys(raw: str):
    keys = {}
    for pair in raw.split(","):
        if ":" in pair:
            token, label = pair.split(":", 1)
            keys[token.strip()] = label.strip()
    return keys

# ---- API database (IOT_api) ----
# Houses everything that belongs to this API server itself rather than to
# the sensor data it reads: the `api_keys` registry table AND the
# `api_request_logs` table (moved here from the air quality database — see
# insert_api_log()/initialize_pools() below). One database, two tables,
# both API-server-owned housekeeping data.
AUTHORIZED_KEYS: Dict[str, str] = {}
_api_keys_lock = threading.Lock()
API_KEYS_REFRESH_INTERVAL_SEC = int(os.getenv("API_KEYS_REFRESH_INTERVAL_SEC", 300))

# ---- IP allowlist (also lives in IOT_api, table `allowed_ips`) ----
# Same registry-in-DB / periodic-refresh pattern as AUTHORIZED_KEYS above,
# so entries can be added/removed with plain SQL and picked up without a
# restart. Checked in the middleware below, before the API key itself.
AUTHORIZED_NETWORKS: List["ipaddress._BaseNetwork"] = []
_ip_allowlist_lock = threading.Lock()
IP_ALLOWLIST_REFRESH_INTERVAL_SEC = int(os.getenv("IP_ALLOWLIST_REFRESH_INTERVAL_SEC", 300))

# ---- Rate limiting ----
# Simple in-memory sliding window: at most RATE_LIMIT_REQUESTS requests per
# RATE_LIMIT_WINDOW_SEC seconds, per API token. Deliberately in-process
# (a dict behind a lock, same pattern as AUTHORIZED_KEYS above) rather than
# Redis/DB-backed, since this deploys as a single `uvicorn.run(app, ...)`
# process behind nginx — see API_BIND_HOST below. If this ever moves to
# multiple worker processes, these counters would need to move to Redis or
# the DB too, since each process would otherwise keep its own separate count
# and the real per-token rate would be RATE_LIMIT_REQUESTS × worker count.
RATE_LIMIT_REQUESTS = int(os.getenv("API_RATE_LIMIT_REQUESTS", 9999))  # APIrateLimitMiddleware below is a no-op if this is set to 0
RATE_LIMIT_WINDOW_SEC = int(os.getenv("API_RATE_LIMIT_WINDOW_SEC", 60))
# Paths exempt from rate limiting — /api/system/status is the public,
# no-API-key health check (see its endpoint below) and is meant to be
# polled by uptime monitors more often than a normal client would call
# a data endpoint.
RATE_LIMIT_EXEMPT_PATHS = {"/api/system/status"}

_rate_limit_hits: Dict[str, deque] = {}
_rate_limit_lock = threading.Lock()


def _is_rate_limited(key: str) -> bool:
    """True if `key` has already made RATE_LIMIT_REQUESTS requests within
    the last RATE_LIMIT_WINDOW_SEC seconds. Records this request's
    timestamp as a side effect whenever it's NOT rate limited, so callers
    don't need a separate 'record this request' step. `key` is a hashed
    API token for authenticated requests, or an IP-derived key for
    requests with no token at all (see the middleware below) — either way
    the number of distinct keys stays small and bounded (one per issued
    API key, plus occasional stray IPs), so the dict is never cleaned up
    separately; that's fine at this scale."""
    now = time.monotonic()
    with _rate_limit_lock:
        hits = _rate_limit_hits.setdefault(key, deque())
        while hits and now - hits[0] > RATE_LIMIT_WINDOW_SEC:
            hits.popleft()
        if len(hits) >= RATE_LIMIT_REQUESTS:
            return True
        hits.append(now)
        return False

# This deployment sits behind nginx (confirmed), so the real client IP
# arrives in a header rather than as the TCP peer address — uvicorn only
# ever sees nginx's own IP as request.client.host. TRUST_PROXY_HEADERS
# defaults on for that reason.
#
# Specifically this trusts X-Real-IP, not X-Forwarded-For — deploy.sh's
# nginx config sets:
#   proxy_set_header X-Real-IP        $remote_addr;              (overwritten every time — safe)
#   proxy_set_header X-Forwarded-For  $proxy_add_x_forwarded_for; (appended to client input — spoofable)
# $proxy_add_x_forwarded_for appends nginx's view of the client onto
# whatever X-Forwarded-For the client already sent, so a client can prepend
# a fake IP and it ends up first in that header. X-Real-IP has no such
# hole: nginx replaces it outright regardless of what the client sends.
#
# This is only safe if BOTH of the following hold on the host:
#   1. nginx is what deploy.sh installs (sets X-Real-IP as above).
#   2. uvicorn is not reachable directly from outside — it must bind to
#      127.0.0.1 (API_BIND_HOST, see below) so requests can only arrive via
#      nginx. If it's reachable directly, anyone can hit it and set
#      X-Real-IP themselves, bypassing the allowlist entirely.
TRUST_PROXY_HEADERS = os.getenv("TRUST_PROXY_HEADERS", "true").strip().lower() == "true"

API_DB = dict(
    host=os.getenv("SYSTEM_DB_HOST", "127.0.0.1"),
    port=int(os.getenv("SYSTEM_DB_PORT", 5432)),
    dbname=os.getenv("API_DB_NAME", "IOT_api"),
    user=os.getenv("SYSTEM_DB_USER", "aq_user"),
    password=os.getenv("SYSTEM_DB_PASSWORD"),
)

AQ_DB = dict(
    host=os.getenv("SYSTEM_DB_HOST", "127.0.0.1"),
    port=int(os.getenv("SYSTEM_DB_PORT", 5432)),
    dbname=os.getenv("AQ_DB_NAME", "IOT_aq_sensor_data"),
    user=os.getenv("SYSTEM_DB_USER", "aq_user"),
    password=os.getenv("SYSTEM_DB_PASSWORD"),
)

SEISMIC_DB = dict(
    host=os.getenv("SYSTEM_DB_HOST", "127.0.0.1"),
    port=int(os.getenv("SYSTEM_DB_PORT", 5432)),
    dbname=os.getenv("SEISMIC_DB_NAME", "IOT_seismic_sensor_data"),
    user=os.getenv("SYSTEM_DB_USER", "aq_user"),
    password=os.getenv("SYSTEM_DB_PASSWORD"),
)

# Separate log database (IOT_service_logs) — same server/credentials as the
# other two, only the database name differs. This is what /api/system/logs
# below actually queries, and where air_quality_ingest.py and seismic_mqtt.py
# mirror their own logs.
LOG_DB = dict(
    host=os.getenv("SYSTEM_DB_HOST", "127.0.0.1"),
    port=int(os.getenv("SYSTEM_DB_PORT", 5432)),
    dbname=os.getenv("LOG_DB_NAME", "IOT_service_logs"),
    user=os.getenv("SYSTEM_DB_USER", "aq_user"),
    password=os.getenv("SYSTEM_DB_PASSWORD"),
)

# Water level stations and readings (written by the dashboard and
# water_level_gsm.py). Same server/credentials, different database.
WATER_DB = dict(
    host=os.getenv("SYSTEM_DB_HOST", "127.0.0.1"),
    port=int(os.getenv("SYSTEM_DB_PORT", 5432)),
    dbname=os.getenv("WATER_LEVEL_DB_NAME", "IOT_water_level"),
    user=os.getenv("SYSTEM_DB_USER", "aq_user"),
    password=os.getenv("SYSTEM_DB_PASSWORD"),
)

# Connection pool sizing — kept modest by default since air_quality_ingest.py
# and seismic_mqtt.py may all be running on the same low-memory Raspberry Pi.
AQ_DB_POOL_MIN = int(os.getenv("AQ_DB_POOL_MIN", 2))
AQ_DB_POOL_MAX = int(os.getenv("AQ_DB_POOL_MAX", 10))
SEISMIC_DB_POOL_MIN = int(os.getenv("SEISMIC_DB_POOL_MIN", 2))
SEISMIC_DB_POOL_MAX = int(os.getenv("SEISMIC_DB_POOL_MAX", 10))
LOG_DB_POOL_MIN = int(os.getenv("LOG_DB_POOL_MIN", 1))
LOG_DB_POOL_MAX = int(os.getenv("LOG_DB_POOL_MAX", 5))
# api_request_logs gets a write on every single request (via the middleware
# below), same traffic pattern as the sensor DBs, so it gets its own
# similarly-sized pool rather than sharing the smaller LOG_DB pool.
API_DB_POOL_MIN = int(os.getenv("API_DB_POOL_MIN", 2))
API_DB_POOL_MAX = int(os.getenv("API_DB_POOL_MAX", 10))

logger = logging.getLogger("monitoring_api")

# Log categories for the dashboard's Logs page (stored in service_logs.category
# by db_logging.py). Messages without one are "system".
DEVICE = {"category": "device"}
SECURITY = {"category": "security"}
logger.setLevel(logging.INFO)
formatter = logging.Formatter("%(asctime)s [%(levelname)s] %(threadName)s: %(message)s")
console_handler = logging.StreamHandler()
console_handler.setFormatter(formatter)
logger.addHandler(console_handler)

# ---- Database-backed logging ----
# Logs are mirrored into the `service_logs` table in the separate
# IOT_service_logs database (shared with air_quality_ingest.py and
# seismic_mqtt.py, tagged service='api_server') instead of a local log file
# — queryable via SQL or GET /api/system/logs below. Console output remains,
# captured by systemd's journal when this runs as a service.
DB_LOG_ENABLED = os.getenv("DB_LOG_ENABLED", "true").strip().lower() == "true"
DB_LOG_TABLE = os.getenv("DB_LOG_TABLE", "service_logs")
if DB_LOG_ENABLED and LOG_DB.get("password"):
    from db_logging import attach_db_logging
    _log_dsn = (
        f"host={LOG_DB['host']} port={LOG_DB['port']} dbname={LOG_DB['dbname']} "
        f"user={LOG_DB['user']} password={LOG_DB['password']}"
    )
    attach_db_logging(logger, _log_dsn, service_name="api_server", table=DB_LOG_TABLE)


def format_api_datetime(dt: datetime) -> str:
    if not dt:
        return None
    
    manila_tz = ZoneInfo("Asia/Manila")

    if dt.tzinfo is None:
        dt = dt.replace(tzinfo=manila_tz)
    else:
        dt = dt.astimezone(manila_tz)
    return dt.strftime("%Y-%m-%dT%H:%M:%S.%f")[:-3] + "+08:00"


# ==========================================================
# CONNECTION POOLS (one per database)
# ==========================================================
_aq_pool = None
_seismic_pool = None
_log_pool = None
_api_pool = None
_water_pool = None
_pool_lock = threading.Lock()


def _validate_config():
    env_path = SCRIPT_DIR / ".env"
    missing = []
    if not AQ_DB.get("password"):
        missing.append("SYSTEM_DB_PASSWORD")

    if missing:
        print("=" * 70)
        print("CONFIG ERROR: could not load required values from .env")
        print(f"Expected .env at: {env_path}")
        print(f"Found file there: {env_path.exists()}")
        print(f"Missing/empty vars: {', '.join(missing)}")
        print("Common causes on Windows:")
        print("  - file got saved as '.env.txt' instead of '.env'")
        print("  - .env is not in the same folder as this script")
        print("  - .env was saved as UTF-16 instead of UTF-8")
        print("=" * 70)
        raise SystemExit(1)


def _ensure_database_exists(db_config, label):
    """Creates db_config['dbname'] if it doesn't exist yet, connecting via
    the 'postgres' maintenance database first."""
    try:
        conn = psycopg2.connect(
            host=db_config["host"], port=db_config["port"], database="postgres",
            user=db_config["user"], password=db_config["password"],
        )
        conn.set_isolation_level(psycopg2.extensions.ISOLATION_LEVEL_AUTOCOMMIT)
        cur = conn.cursor()
        cur.execute("SELECT 1 FROM pg_database WHERE datname = %s", (db_config["dbname"],))
        if not cur.fetchone():
            cur.execute(f'CREATE DATABASE "{db_config["dbname"]}"')
            logger.info(f"Database '{db_config['dbname']}' created successfully.")
        cur.close()
        conn.close()
    except Exception as e:
        logger.error(f"Could not ensure '{db_config['dbname']}' exists ({label}): {e}")


def _ensure_aq_tables_exist():
    """Safety net so /api/aq/* endpoints don't 500 with 'relation does not
    exist' if this API happens to start before air_quality_ingest.py ever
    has (fresh deployment, different start order, etc.). Only creates the
    two tables this API actually reads (stations, sensor_data) with
    IF NOT EXISTS — it does not touch indexes, migrations, or anything
    else. air_quality_ingest.py's create_tables() remains the source of
    truth for that schema; if it changes, mirror the change here too."""
    conn = _aq_pool.getconn()
    try:
        cur = conn.cursor()
        cur.execute("CREATE EXTENSION IF NOT EXISTS timescaledb CASCADE;")
        cur.execute("""
        CREATE TABLE IF NOT EXISTS stations (
            station_mn VARCHAR(32) PRIMARY KEY,
            station_name VARCHAR(100),
            enabled BOOLEAN NOT NULL DEFAULT TRUE,
            latitude DOUBLE PRECISION,
            longitude DOUBLE PRECISION,
            lead_ip VARCHAR(64),
            lead_port INTEGER,
            lead_slave INTEGER,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
        """)
        cur.execute("""
        CREATE TABLE IF NOT EXISTS sensor_data (
            station_mn VARCHAR(32) NOT NULL REFERENCES stations(station_mn),
            ip_address INET,
            data_time TIMESTAMP NOT NULL,
            pm25 DOUBLE PRECISION, pm10 DOUBLE PRECISION, tsp DOUBLE PRECISION,
            ozone DOUBLE PRECISION, carbon_monoxide DOUBLE PRECISION,
            sulfur_dioxide DOUBLE PRECISION, nitrogen_dioxide DOUBLE PRECISION,
            temperature DOUBLE PRECISION, humidity DOUBLE PRECISION,
            rain DOUBLE PRECISION, wind_speed DOUBLE PRECISION,
            wind_direction DOUBLE PRECISION, air_pressure DOUBLE PRECISION,
            noise DOUBLE PRECISION, lead DOUBLE PRECISION,
            lead_temperature DOUBLE PRECISION,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        );
        """)
        cur.execute("SELECT create_hypertable('sensor_data', 'data_time', if_not_exists => TRUE, migrate_data => TRUE);")
        cur.execute("CREATE INDEX IF NOT EXISTS idx_station_time ON sensor_data(station_mn, data_time DESC);")
        conn.commit()
    except Exception as e:
        conn.rollback()
        logger.error(f"AQ table safety-net setup failed: {e}")
    finally:
        _aq_pool.putconn(conn)


def initialize_pools():
    global _aq_pool, _seismic_pool, _log_pool, _api_pool, _water_pool
    _validate_config()
    with _pool_lock:
        if _aq_pool is None:
            # Ensure IOT_aq_sensor_data exists in case this API starts before
            # air_quality_ingest.py ever has (fresh deployment, different
            # start order, etc.) — without this, ThreadedConnectionPool()
            # below raises immediately and, uncaught, takes the whole
            # process down before uvicorn even starts.
            _ensure_database_exists(AQ_DB, label="ahead of AQ DB pool init")
            _aq_pool = pool.ThreadedConnectionPool(minconn=AQ_DB_POOL_MIN, maxconn=AQ_DB_POOL_MAX, **AQ_DB)
            _ensure_aq_tables_exist()
            logger.info("Air quality DB pool ready.")
        if _seismic_pool is None:
            # Same reasoning as AQ_DB above, for IOT_seismic_sensor_data.
            _ensure_database_exists(SEISMIC_DB, label="ahead of seismic DB pool init")
            _seismic_pool = pool.ThreadedConnectionPool(minconn=SEISMIC_DB_POOL_MIN, maxconn=SEISMIC_DB_POOL_MAX, **SEISMIC_DB)
            logger.info("Seismic DB pool ready.")
        if _log_pool is None:
            # Ensure IOT_service_logs exists in case this process starts
            # before air_quality_ingest.py / seismic_mqtt.py ever have.
            _ensure_database_exists(LOG_DB, label="ahead of log pool init")
            _log_pool = pool.ThreadedConnectionPool(minconn=LOG_DB_POOL_MIN, maxconn=LOG_DB_POOL_MAX, **LOG_DB)
            logger.info("Log DB pool ready.")
        if _api_pool is None:
            # Ensure IOT_api exists ahead of the pool — initialize_api_keys_table()
            # also ensures it (for the api_keys table) but that runs after this,
            # and this pool is what api_request_logs needs immediately below.
            _ensure_database_exists(API_DB, label="ahead of API DB pool init")
            _api_pool = pool.ThreadedConnectionPool(minconn=API_DB_POOL_MIN, maxconn=API_DB_POOL_MAX, **API_DB)
            logger.info("API DB pool ready.")
        if _water_pool is None:
            # Optional: the water level endpoints answer 503 without it,
            # everything else keeps working.
            try:
                _ensure_database_exists(WATER_DB, label="ahead of water level DB pool init")
                _water_pool = pool.ThreadedConnectionPool(minconn=1, maxconn=5, **WATER_DB)
                logger.info("Water level DB pool ready.")
            except Exception as e:
                logger.error(f"Water level DB pool not available: {e}")

        # api_request_logs lives in the API DB (IOT_api) — this server's own
        # housekeeping data, not sensor data, so it doesn't belong in AQ_DB.
        conn = _api_pool.getconn()
        try:
            cur = conn.cursor()
            # IOT_api is a brand-new database the first time this runs, so
            # unlike AQ_DB/SEISMIC_DB (which air_quality_ingest.py and
            # seismic_mqtt.py already ran this against) it needs its own
            # timescaledb extension before create_hypertable() below exists.
            cur.execute("CREATE EXTENSION IF NOT EXISTS timescaledb CASCADE;")
            cur.execute("""
                CREATE TABLE IF NOT EXISTS api_request_logs (
                    id BIGSERIAL NOT NULL,
                    client_ip INET,
                    method VARCHAR(10),
                    path TEXT,
                    status_code INT,
                    duration_ms DOUBLE PRECISION,
                    api_key_owner VARCHAR(100),
                    api_key_used VARCHAR(100),
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id, created_at)
                );
            """)
            # Self-heal for a table that already existed before the id
            # column did (same fix as service_logs in db_logging.py).
            # Idempotent — safe to run on every startup.
            cur.execute("ALTER TABLE api_request_logs ADD COLUMN IF NOT EXISTS id BIGSERIAL;")
            cur.execute("ALTER TABLE api_request_logs ALTER COLUMN id SET NOT NULL;")
            # The Dashboard's API log page marks entries as seen (ApiLog.seen_at).
            cur.execute("ALTER TABLE api_request_logs ADD COLUMN IF NOT EXISTS seen_at TIMESTAMPTZ;")
            cur.execute("""
                DO $$
                BEGIN
                    IF NOT EXISTS (
                        SELECT 1 FROM pg_constraint
                        WHERE conrelid = 'api_request_logs'::regclass
                          AND contype = 'p'
                    ) THEN
                        ALTER TABLE api_request_logs ADD PRIMARY KEY (id, created_at);
                    END IF;
                END $$;
            """)
            # Migration for tables created before api_key_used existed.
            cur.execute("""
                SELECT 1 FROM information_schema.columns
                WHERE table_name='api_request_logs' AND column_name='api_key_used';
            """)
            if not cur.fetchone():
                cur.execute("ALTER TABLE api_request_logs ADD COLUMN api_key_used VARCHAR(100);")
            cur.execute("SELECT create_hypertable('api_request_logs', 'created_at', if_not_exists => TRUE, migrate_data => TRUE);")
            cur.execute("CREATE INDEX IF NOT EXISTS idx_api_logs_composite ON api_request_logs(path, created_at DESC);")
            conn.commit()
        except Exception as e:
            conn.rollback()
            logger.exception(f"API log table setup failed: {e}")
        finally:
            _api_pool.putconn(conn)


def get_aq_conn():
    return _aq_pool.getconn()


def release_aq_conn(conn):
    if conn:
        try:
            _aq_pool.putconn(conn)
        except Exception:
            conn.close()


def get_api_conn():
    return _api_pool.getconn()


def release_api_conn(conn):
    if conn:
        try:
            _api_pool.putconn(conn)
        except Exception:
            conn.close()


# ==========================================================
# API KEY REGISTRY (IOT_api)
# ==========================================================
def _migrate_plaintext_api_keys_if_needed(cur, conn):
    """One-time upgrade path: older deployments of this script stored API
    keys in plaintext (a `token` column). If that column is still present,
    hash every existing token in place and drop the plaintext column, so a
    raw key is never stored anywhere. No-ops if the table's already on the
    hashed schema.

    IMPORTANT: this makes plaintext keys unrecoverable from the DB
    afterward — hashing can't be undone. If a key's raw value isn't
    recorded somewhere else already (the original API_KEYS in .env, a
    password manager, etc.), issuing a fresh key is the only recovery
    option for whoever holds it, once this migration runs."""
    cur.execute("""
        SELECT 1 FROM information_schema.columns
        WHERE table_name = 'api_keys' AND column_name = 'token';
    """)
    if not cur.fetchone():
        return  # already hashed-only, nothing to migrate

    logger.info("'api_keys' table still has plaintext tokens — migrating to hashed storage now.")
    cur.execute("ALTER TABLE api_keys ADD COLUMN IF NOT EXISTS token_hash VARCHAR(64);")
    cur.execute("SELECT token, owner_label FROM api_keys;")
    rows = cur.fetchall()
    for token, owner_label in rows:
        cur.execute("UPDATE api_keys SET token_hash = %s WHERE token = %s;", (_hash_token(token), token))

    # Drop whatever the primary key constraint on the old `token` column is
    # actually named, rather than assuming "api_keys_pkey".
    cur.execute("""
        SELECT tc.constraint_name FROM information_schema.table_constraints tc
        JOIN information_schema.key_column_usage kcu ON tc.constraint_name = kcu.constraint_name
        WHERE tc.table_name = 'api_keys' AND tc.constraint_type = 'PRIMARY KEY' AND kcu.column_name = 'token';
    """)
    pk = cur.fetchone()
    if pk:
        cur.execute(f'ALTER TABLE api_keys DROP CONSTRAINT "{pk[0]}";')

    cur.execute("ALTER TABLE api_keys ALTER COLUMN token_hash SET NOT NULL;")
    cur.execute("ALTER TABLE api_keys ADD PRIMARY KEY (token_hash);")
    cur.execute("ALTER TABLE api_keys DROP COLUMN token;")
    conn.commit()
    logger.info(f"Migrated {len(rows)} API key(s) to hashed storage. Plaintext tokens are no longer stored anywhere.")


def _migrate_api_keys_from_env_if_needed(cur, conn):
    """One-time bootstrap: if the api_keys table is empty and API_KEYS is
    still set in .env, import it (hashed). Only fires on an empty table, so
    it never overwrites keys that were added/edited/revoked through the
    database afterwards."""
    cur.execute("SELECT COUNT(*) FROM api_keys;")
    if cur.fetchone()[0] > 0:
        return
    env_keys = _parse_api_keys(os.getenv("API_KEYS", ""))
    if not env_keys:
        return
    logger.info(f"'api_keys' table is empty — importing {len(env_keys)} key(s) from .env's API_KEYS (one-time).")
    for token, label in env_keys.items():
        cur.execute("""
            INSERT INTO api_keys (token_hash, owner_label, enabled)
            VALUES (%s, %s, TRUE)
            ON CONFLICT (token_hash) DO NOTHING;
        """, (_hash_token(token), label))
    conn.commit()
    logger.info(
        f"Migrated {len(env_keys)} API key(s) into the database as hashed tokens. The database is "
        f"now the source of truth for API keys — API_KEYS in .env won't be read again automatically. "
        f"Manage keys by inserting/updating/deleting rows in the 'api_keys' table (store the SHA-256 "
        f"hex digest of the raw token as token_hash) from here on."
    )


def initialize_api_keys_table():
    """Ensures IOT_api and its api_keys table exist (hashed-token schema),
    migrates any pre-existing plaintext tokens or .env-based keys if
    needed, then loads the initial key set into memory."""
    _ensure_database_exists(API_DB, label="ahead of API key table init")
    try:
        conn = psycopg2.connect(**API_DB)
        cur = conn.cursor()
        cur.execute("""
            CREATE TABLE IF NOT EXISTS api_keys (
                token_hash VARCHAR(64) PRIMARY KEY,
                owner_label VARCHAR(100) NOT NULL,
                enabled BOOLEAN NOT NULL DEFAULT TRUE,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
        """)
        conn.commit()
        _migrate_plaintext_api_keys_if_needed(cur, conn)
        _migrate_api_keys_from_env_if_needed(cur, conn)
        cur.close()
        conn.close()
    except Exception as e:
        logger.error(f"'api_keys' table setup failed: {e}")

    refresh_api_keys(initial=True)
    threading.Thread(target=api_keys_refresh_loop, daemon=True, name="ApiKeysRefresh").start()


def load_api_keys_from_db() -> Dict[str, str]:
    conn = psycopg2.connect(**API_DB)
    try:
        cur = conn.cursor()
        cur.execute("SELECT token_hash, owner_label FROM api_keys WHERE enabled = TRUE;")
        return {token_hash: label for token_hash, label in cur.fetchall()}
    finally:
        conn.close()


def refresh_api_keys(initial=False):
    global AUTHORIZED_KEYS
    try:
        keys = load_api_keys_from_db()
        with _api_keys_lock:
            AUTHORIZED_KEYS = keys
        if initial:
            if keys:
                logger.info(f"Loaded {len(keys)} API key(s) from the database.")
            else:
                logger.warning(
                    "No enabled API keys found in 'api_keys' — every request will be rejected "
                    "until at least one row is added/enabled in that table."
                )
        else:
            logger.debug(f"API key registry refreshed from database ({len(keys)} key(s)).")
    except Exception as e:
        logger.error(f"Failed to refresh API key registry from database: {e}")


def get_authorized_keys() -> Dict[str, str]:
    """Thread-safe snapshot of the current API key registry."""
    with _api_keys_lock:
        return dict(AUTHORIZED_KEYS)


def api_keys_refresh_loop():
    while True:
        time.sleep(API_KEYS_REFRESH_INTERVAL_SEC)
        refresh_api_keys()


def initialize_ip_allowlist_table():
    """Ensures IOT_api and its allowed_ips table exist, then loads the
    initial registry into memory. Rows can hold a single IP ('203.0.113.7')
    or a CIDR range ('203.0.113.0/24') — both are parsed the same way by
    ipaddress.ip_network(..., strict=False)."""
    _ensure_database_exists(API_DB, label="ahead of IP allowlist table init")
    try:
        conn = psycopg2.connect(**API_DB)
        cur = conn.cursor()
        cur.execute("""
            CREATE TABLE IF NOT EXISTS allowed_ips (
                cidr VARCHAR(43) PRIMARY KEY,
                label VARCHAR(100) NOT NULL,
                enabled BOOLEAN NOT NULL DEFAULT TRUE,
                created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
            );
        """)
        conn.commit()
        cur.close()
        conn.close()
    except Exception as e:
        logger.error(f"'allowed_ips' table setup failed: {e}")

    refresh_ip_allowlist(initial=True)
    threading.Thread(target=ip_allowlist_refresh_loop, daemon=True, name="IpAllowlistRefresh").start()


def load_allowed_networks_from_db() -> List["ipaddress._BaseNetwork"]:
    conn = psycopg2.connect(**API_DB)
    try:
        cur = conn.cursor()
        cur.execute("SELECT cidr FROM allowed_ips WHERE enabled = TRUE;")
        networks = []
        for (cidr,) in cur.fetchall():
            try:
                networks.append(ipaddress.ip_network(cidr.strip(), strict=False))
            except ValueError:
                logger.error(f"Skipping invalid entry in 'allowed_ips': {cidr!r}")
        return networks
    finally:
        conn.close()


def refresh_ip_allowlist(initial=False):
    global AUTHORIZED_NETWORKS
    try:
        networks = load_allowed_networks_from_db()
        with _ip_allowlist_lock:
            AUTHORIZED_NETWORKS = networks
        if initial:
            if networks:
                logger.info(f"Loaded {len(networks)} allowed IP/CIDR entr(y/ies) from the database.")
            else:
                logger.warning(
                    "No enabled entries found in 'allowed_ips' — every request will be rejected "
                    "until at least one row is added/enabled in that table, e.g.:\n"
                    "  INSERT INTO allowed_ips (cidr, label) VALUES ('203.0.113.7', 'office');"
                )
        else:
            logger.debug(f"IP allowlist refreshed from database ({len(networks)} entr(y/ies)).")
    except Exception as e:
        logger.error(f"Failed to refresh IP allowlist from database: {e}")


def get_authorized_networks() -> List["ipaddress._BaseNetwork"]:
    with _ip_allowlist_lock:
        return list(AUTHORIZED_NETWORKS)


def ip_allowlist_refresh_loop():
    while True:
        time.sleep(IP_ALLOWLIST_REFRESH_INTERVAL_SEC)
        refresh_ip_allowlist()


def get_client_ip(request: Request) -> str:
    """Real client IP, accounting for nginx sitting in front (see
    TRUST_PROXY_HEADERS above). Uses X-Real-IP, which deploy.sh's nginx
    config always overwrites to $remote_addr — not X-Forwarded-For, which
    that same config builds with $proxy_add_x_forwarded_for and is
    therefore spoofable by the client. Falls back to the direct TCP peer
    if the header is missing, so this degrades safely if nginx config
    drifts — though that fallback would then be nginx's own IP, not the
    client's."""
    if TRUST_PROXY_HEADERS:
        real_ip = request.headers.get("X-Real-IP")
        if real_ip:
            return real_ip.strip()
    return request.client.host if request.client else "Unknown"


def is_ip_allowed(client_ip: str) -> bool:
    try:
        addr = ipaddress.ip_address(client_ip)
    except ValueError:
        return False
    return any(addr in network for network in get_authorized_networks())


def get_seismic_conn():
    return _seismic_pool.getconn()


def release_seismic_conn(conn):
    if conn:
        try:
            _seismic_pool.putconn(conn)
        except Exception:
            conn.close()


def get_water_conn():
    if _water_pool is None:
        raise HTTPException(status_code=503, detail="Water level database is not available.")
    return _water_pool.getconn()


def release_water_conn(conn):
    if conn:
        try:
            _water_pool.putconn(conn)
        except Exception:
            conn.close()


def _num(v, digits=3):
    return round(float(v), digits) if v is not None else None


def water_level_status(last_update, interval_minutes, now):
    """Same rule as the dashboard: online within one reporting interval
    (+2 min for SMS delivery), idle until a second interval is missed."""
    if last_update is None:
        return "offline"
    minutes = (now - last_update).total_seconds() / 60
    if minutes <= interval_minutes + 2:
        return "online"
    if minutes <= 2 * interval_minutes + 2:
        return "idle"
    return "offline"


def map_water_station_to_json(row, now):
    interval = max(1, int(row.get("report_interval_minutes") or 15))
    return {
        "station_mn": row["station_mn"],
        "station_name": row.get("station_name"),
        "location": {"name": row.get("location"), "latitude": _num(row.get("latitude"), 7), "longitude": _num(row.get("longitude"), 7)},
        "status": water_level_status(row.get("recorded_at"), interval, now),
        "report_interval_minutes": interval,
        "last_update": format_api_datetime(row["recorded_at"]) if row.get("recorded_at") else None,
        "water_level_m": _num(row.get("water_level")),
        "distance_m": _num(row.get("distance")),
        "installation_height_m": _num(row.get("installation_height"), 2),
        "battery_v": _num(row.get("battery_voltage"), 2),
        "temperature_c": _num(row.get("temperature"), 1),
        "maintenance": bool(row.get("maintenance")),
    }


# Latest reading per enabled station. sensor_data.distance arrived in a later
# dashboard migration, hence the to_jsonb() lookup instead of a column name.
WATER_LATEST_SQL = """
    SELECT s.station_mn, s.station_name, s.location, s.latitude, s.longitude,
           s.installation_height, s.report_interval_minutes, s.maintenance,
           r.recorded_at, r.water_level, r.battery_voltage, r.temperature,
           (to_jsonb(r) ->> 'distance')::double precision AS distance
    FROM stations s
    LEFT JOIN LATERAL (
        SELECT * FROM sensor_data d
        WHERE d.station_mn = s.station_mn
        ORDER BY d.recorded_at DESC LIMIT 1
    ) r ON TRUE
    WHERE s.deleted_at IS NULL AND s.enabled {extra}
    ORDER BY s.station_mn
"""


def get_log_conn():
    return _log_pool.getconn()


def release_log_conn(conn):
    if conn:
        try:
            _log_pool.putconn(conn)
        except Exception:
            conn.close()


def insert_api_log(client_ip, method, path, status_code, duration_ms, api_key_owner, api_key_used):
    conn = None
    try:
        conn = get_api_conn()
        cur = conn.cursor()
        cur.execute("""
            INSERT INTO api_request_logs (client_ip, method, path, status_code, duration_ms, api_key_owner, api_key_used)
            VALUES (%s, %s, %s, %s, %s, %s, %s)
        """, (client_ip, method, path, status_code, duration_ms, api_key_owner, api_key_used))
        conn.commit()
    except Exception as e:
        if conn:
            conn.rollback()
        logger.error(f"Error logging API request: {e}")
    finally:
        release_api_conn(conn)


# ==========================================================
# FASTAPI APP
# ==========================================================
app = FastAPI(
    title="Environmental Monitoring System (Air Quality + Seismic)",
    version="1.0",
    description="""Read-only REST endpoints backed by the Air Quality and Seismic TimescaleDB databases.""",
    docs_url="/api/docs",
    redoc_url="/api/redoc",
    openapi_url="/api/openapi.json",
)
api_key_header = APIKeyHeader(name="X-API-Key", auto_error=True)


def _hash_token(raw_token: str) -> str:
    """API keys are high-entropy random secrets, not user-chosen passwords —
    so a plain SHA-256 hash is the right tool here, the same approach
    GitHub/Stripe/etc. use for API tokens. This deliberately isn't a slow
    salted KDF (bcrypt/scrypt): those exist to resist brute-forcing a
    low-entropy secret, which doesn't apply to a random 32+ byte token.
    Only this hash is ever stored; the raw token itself never touches the
    database."""
    return hashlib.sha256(raw_token.encode("utf-8")).hexdigest()


def verify_api_key(api_key: str = Security(api_key_header)):
    if _hash_token(api_key) not in get_authorized_keys():
        raise HTTPException(status_code=403, detail="Unauthorized request: Invalid API Token")
    return api_key


def _mask_token(raw_token):
    """Never put a usable token in service_logs (queryable via the
    /api/system/logs endpoint by any valid API client) — only the last 4
    characters, enough to distinguish keys in logs without exposing them."""
    if not raw_token:
        return "None"
    if len(raw_token) <= 4:
        return "*" * len(raw_token)
    return f"...{raw_token[-4:]}"


@app.middleware("http")
async def monitor_and_log_api_requests(request: Request, call_next):
    start_time = time.time()
    client_ip = get_client_ip(request)
    method = request.method
    path = request.url.path

    # IP allowlist is checked first, ahead of the API key and ahead of any
    # route/DB work — an unlisted IP never even reaches verify_api_key.
    if not is_ip_allowed(client_ip):
        duration_ms = round((time.time() - start_time) * 1000, 2)
        logger.error(f"[API] BLOCKED (IP not allowlisted): {client_ip} -> {method} {path}", extra=SECURITY)
        threading.Thread(
            target=insert_api_log,
            args=(client_ip, method, path, 403, duration_ms, "Blocked/IP", "N/A"),
            daemon=True,
        ).start()
        return JSONResponse(status_code=403, content={"detail": "Unauthorized request: IP address not allowed"})

    raw_token = request.headers.get("X-API-Key")
    hashed_token = _hash_token(raw_token) if raw_token else None
    api_key_owner = get_authorized_keys().get(hashed_token, "Unauthorized/None") if hashed_token else "Unauthorized/None"
    masked_token = _mask_token(raw_token)

    # Rate limit per API token — falls back to a per-IP key when no token
    # was sent at all, so that case isn't one shared unlimited bucket for
    # every anonymous caller. Exempt paths (the public health check) skip
    # this entirely. Real invalid-token requests still get a normal 403
    # from verify_api_key below/inside the route; this only ever adds a
    # 429 on top for a key (or IP) that's exceeded the request rate.
    if path not in RATE_LIMIT_EXEMPT_PATHS:
        rate_limit_key = hashed_token if hashed_token else f"ip:{client_ip}"
        if _is_rate_limited(rate_limit_key):
            duration_ms = round((time.time() - start_time) * 1000, 2)
            if throttled(f"rate-limited:{rate_limit_key}", minutes=5):  # every blocked request otherwise
              logger.warning(
                f"[API] RATE LIMITED: {client_ip} ({api_key_owner}, token: {masked_token}) -> {method} {path}"
            )
            threading.Thread(
                target=insert_api_log,
                args=(client_ip, method, path, 429, duration_ms, api_key_owner, masked_token),
                daemon=True,
            ).start()
            return JSONResponse(
                status_code=429,
                content={
                    "detail": f"Rate limit exceeded: max {RATE_LIMIT_REQUESTS} requests "
                              f"per {RATE_LIMIT_WINDOW_SEC}s per API token."
                },
                headers={"Retry-After": str(RATE_LIMIT_WINDOW_SEC)},
            )

    response = await call_next(request)

    duration_ms = round((time.time() - start_time) * 1000, 2)
    status_code = response.status_code

    if status_code == 403:
        logger.error(
            f"[API] INVALID API TOKEN from {client_ip} -> {method} {path} | token used: {masked_token}"
        )
    else:
        # DEBUG, not INFO: every request is already a row in api_request_logs
        # (API Logs page), so logging it again here doubled the log volume.
        logger.debug(
            f"[API] {client_ip} ({api_key_owner}, token: {masked_token}) -> {method} {path} | "
            f"Status: {status_code} | {duration_ms}ms"
        )

    threading.Thread(
        target=insert_api_log,
        # masked_token, not raw_token: api_request_logs is a database table,
        # not just a text log — the raw key has no business being stored
        # there any more than in service_logs (which _mask_token was
        # already written to protect).
        args=(client_ip, method, path, status_code, duration_ms, api_key_owner, masked_token),
        daemon=True,
    ).start()

    return response


# ----------------------------------------------------------
# AIR QUALITY ENDPOINTS
# ----------------------------------------------------------

# Sensor/weather measurement columns that should read as 0 rather than null
# when there's no value on record — e.g. a station that has never reported
# a given sensor, or an older row written before air_quality_ingest.py was
# changed to store 0 instead of NULL for a missing reading.
AQ_MEASUREMENT_FIELDS = [
    "temperature", "humidity", "air_pressure", "rain", "wind_speed",
    "wind_direction", "noise", "pm25", "pm10", "tsp", "carbon_monoxide",
    "sulfur_dioxide", "nitrogen_dioxide", "ozone", "lead", "lead_temperature",
]


def _zero_fill_measurements(row):
    """Mutates a DB row (dict-like) in place so any AQ_MEASUREMENT_FIELDS
    key holding NULL reads as 0 instead of null in the JSON response."""
    for field in AQ_MEASUREMENT_FIELDS:
        if row.get(field) is None:
            row[field] = 0
    return row


# ==========================================================
# TEMPORARY: fallback fill for station 4101025U122007
# ----------------------------------------------------------
# 4101025U122007 has no PM2.5/PM10/TSP/NO2 sensor deployed yet. Until it
# does, whenever its own reading for those 4 values is NULL, this backfills
# them from 4101025U122011's latest reading with independent +/-5% jitter
# (so the 4 values aren't identical to .011's), and flags the response via
# pollutants.estimated / estimated_source so nothing downstream — this API's
# consumers included — mistakes it for a real .007 sensor reading.
#
# DELETE THIS BLOCK, its two call sites below (in aq_latest_all and
# aq_latest_station), and the estimated/estimated_source fields on
# AQPollutants once .007 has a real sensor reporting.
# ==========================================================
FALLBACK_TARGET_MN = "4101025U122007"
FALLBACK_SOURCE_MN = "4101025U122011"
FALLBACK_JITTER_FRACTION = 0.05
# How stale the source station's latest reading can be before we skip the
# fallback entirely, rather than serving an old value under .007's name.
FALLBACK_MAX_SOURCE_AGE_SEC = int(os.getenv("AQ_FALLBACK_MAX_SOURCE_AGE_SEC", 600))
FALLBACK_FIELDS = ["pm25", "pm10", "tsp", "nitrogen_dioxide"]


def _jitter(value):
    if value is None:
        return None
    factor = 1 + random.uniform(-FALLBACK_JITTER_FRACTION, FALLBACK_JITTER_FRACTION)
    return round(value * factor, 2)


def _needs_fallback(value):
    """True if a stored pollutant value should be treated as 'missing' and
    eligible for the temporary fallback — either NULL, or the legacy 0
    some older ingest rows used in place of NULL (see _zero_fill_measurements
    above). A real PM2.5/PM10/TSP/NO2 reading of exactly 0.0 doesn't happen
    in practice, so treating stored 0 as missing here is safe."""
    return value is None or value == 0


def _apply_temporary_fallback(conn, row):
    """Mutates `row` in place, filling any missing FALLBACK_FIELDS on the
    fallback target station from the source station's latest reading.
    Returns True if a fallback value was actually applied (so the caller
    can flag the response), False otherwise — including when the row
    already has real values, or the source has none / only stale ones."""
    if row.get("station_mn") != FALLBACK_TARGET_MN:
        return False

    if all(not _needs_fallback(row.get(f)) for f in FALLBACK_FIELDS):
        logger.debug(f"[fallback] {FALLBACK_TARGET_MN}: all 4 fields already have real values — skipping.")
        return False

    cur = conn.cursor(cursor_factory=RealDictCursor)
    cur.execute(f"""
        SELECT data_time, {', '.join(FALLBACK_FIELDS)}
        FROM sensor_data
        WHERE station_mn = %s
        ORDER BY data_time DESC LIMIT 1;
    """, (FALLBACK_SOURCE_MN,))
    source = cur.fetchone()
    if not source or not source["data_time"]:
        if throttled("fallback-no-source"):  # every request otherwise
            logger.warning(f"[fallback] {FALLBACK_TARGET_MN}: source {FALLBACK_SOURCE_MN} has no sensor_data rows at all — skipping.")
        return False

    # data_time is naive UTC (see map_aq_station_row_to_json).
    source_time_utc = source["data_time"].replace(tzinfo=timezone.utc)
    age_sec = (datetime.now(timezone.utc) - source_time_utc).total_seconds()
    if age_sec > FALLBACK_MAX_SOURCE_AGE_SEC:
        if throttled("fallback-stale"):  # every request otherwise
          logger.warning(
            f"[fallback] {FALLBACK_TARGET_MN}: source {FALLBACK_SOURCE_MN}'s latest reading is "
            f"{age_sec:.0f}s old (max {FALLBACK_MAX_SOURCE_AGE_SEC}s) — skipping rather than "
            f"serving a stale value under a fresh timestamp."
        )
        return False

    filled_any = False
    filled_fields = []
    for field in FALLBACK_FIELDS:
        if _needs_fallback(row.get(field)) and not _needs_fallback(source.get(field)):
            row[field] = _jitter(source[field])
            filled_any = True
            filled_fields.append(field)
    # Runs on every request for that station, so DEBUG to keep it out of service_logs.
    logger.debug(
        f"[fallback] {FALLBACK_TARGET_MN}: filled {filled_fields or '(none — source also missing those fields)'} "
        f"from {FALLBACK_SOURCE_MN} (source age {age_sec:.0f}s)."
    )
    return filled_any


def map_aq_station_row_to_json(row, now):
    _zero_fill_measurements(row)
    status = "offline"
    last_update_str = None
    if row['data_time']:
        # data_time is stored as naive UTC (ingest writes datetime.now(utc);
        # the Dashboard reads it the same way) — tag it as UTC, then shift.
        last_update_utc = row['data_time'].replace(tzinfo=timezone.utc)
        last_update_str = format_api_datetime(last_update_utc)
        if (now - last_update_utc).total_seconds() < 900:
            status = "online"

    return {
        "station_mn": row['station_mn'],
        "friendly_name": row['station_name'],
        "location": {"latitude": row['latitude'], "longitude": row['longitude']},
        "status": status,
        "last_update": last_update_str,
        "weather": {
            "temperature": row['temperature'],
            "humidity": row['humidity'],
            "pressure": row['air_pressure'],
            "rain": row['rain'],
            "wind_speed": row['wind_speed'],
            "wind_direction": row['wind_direction'],
            "noise": row['noise'],
        },
        "pollutants": {
            "pm2_5": row['pm25'],
            "pm10": row['pm10'],
            "tsp": row['tsp'],
            "co": row['carbon_monoxide'],
            "so2": row['sulfur_dioxide'],
            "no2": row['nitrogen_dioxide'],
            "o3": row['ozone'],
            "pb": row['lead'],
            "pb_temp": row['lead_temperature'],
        },
        "maintenance": bool(row.get('maintenance')),
    }


@app.get(
    "/api/air-quality/stations/latest",
    tags=["Air Quality - Live"],
    summary="Latest reading for every air quality station",
    description="Returns the most recent sensor reading for each registered air quality station, including weather and pollutant values.",
    response_model=AQStationsLatestResponse,
    responses=AUTHED_RESPONSES,
)
def aq_latest_all(api_key: str = Depends(verify_api_key)):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT DISTINCT ON (st.station_mn)
                st.station_mn, st.station_name, st.latitude, st.longitude, st.maintenance, s.data_time,
                s.temperature, s.humidity, s.air_pressure, s.rain, s.wind_speed, s.wind_direction, s.noise,
                s.pm25, s.pm10, s.tsp, s.carbon_monoxide, s.sulfur_dioxide,
                s.nitrogen_dioxide, s.ozone, s.lead, s.lead_temperature
            FROM stations st
            LEFT JOIN sensor_data s ON st.station_mn = s.station_mn
            ORDER BY st.station_mn, s.data_time DESC NULLS LAST;
        """)
        rows = cur.fetchall()
        # TEMPORARY: see _apply_temporary_fallback definition above.
        fallback_applied = {r["station_mn"]: _apply_temporary_fallback(conn, r) for r in rows}

        now = datetime.now(timezone.utc)
        stations_list = [map_aq_station_row_to_json(r, now) for r in rows]
        for s in stations_list:
            if fallback_applied.get(s["station_mn"]):
                s["pollutants"]["estimated"] = True
                s["pollutants"]["estimated_source"] = FALLBACK_SOURCE_MN

        # Top-level "timestamp" = the actual latest saved reading across all
        # stations (max data_time), not the moment this request was handled.
        # data_time is naive UTC — tag it, format_api_datetime shifts to Manila.
        data_times = [r['data_time'] for r in rows if r['data_time']]
        if data_times:
            response_timestamp = format_api_datetime(max(data_times).replace(tzinfo=timezone.utc))
        else:
            response_timestamp = format_api_datetime(now)

        return {"timestamp": response_timestamp, "total_stations": len(stations_list), "stations": stations_list}
    except Exception as e:
        logger.error(f"AQ latest error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_aq_conn(conn)


@app.get(
    "/api/air-quality/stations/{station_mn}/latest",
    tags=["Air Quality - Live"],
    summary="Latest reading for one air quality station",
    description="Returns the most recent sensor reading for a single station, identified by its monitoring number (station_mn).",
    response_model=AQStationLatestResponse,
    responses=AUTHED_LOOKUP_RESPONSES,
)
def aq_latest_station(
    station_mn: str = ApiPath(..., description="Station monitoring number, e.g. '4101025U122041'."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT st.station_mn, st.station_name, st.latitude, st.longitude, st.maintenance, s.data_time,
                   s.temperature, s.humidity, s.air_pressure, s.rain, s.wind_speed, s.wind_direction, s.noise,
                   s.pm25, s.pm10, s.tsp, s.carbon_monoxide, s.sulfur_dioxide,
                   s.nitrogen_dioxide, s.ozone, s.lead, s.lead_temperature
            FROM stations st
            LEFT JOIN sensor_data s ON st.station_mn = s.station_mn
            WHERE st.station_mn = %s
            ORDER BY s.data_time DESC NULLS LAST LIMIT 1;
        """, (station_mn,))
        row = cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")

        # TEMPORARY: see _apply_temporary_fallback definition above.
        fallback_applied = _apply_temporary_fallback(conn, row)

        now = datetime.now(timezone.utc)
        station_json = map_aq_station_row_to_json(row, now)
        if fallback_applied:
            station_json["pollutants"]["estimated"] = True
            station_json["pollutants"]["estimated_source"] = FALLBACK_SOURCE_MN
        response_timestamp = station_json["last_update"] or format_api_datetime(now)
        return {"timestamp": response_timestamp, "station": station_json}
    except HTTPException:
        raise
    except Exception as e:
        logger.error(f"AQ single station error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_aq_conn(conn)


def _aq_avg_query(interval: str):
    return f"""
        SELECT st.station_mn, st.station_name,
               ROUND(AVG(s.temperature)::numeric, 2) as temperature,
               ROUND(AVG(s.humidity)::numeric, 2) as humidity,
               ROUND(AVG(s.air_pressure)::numeric, 2) as air_pressure,
               ROUND(AVG(s.rain)::numeric, 2) as rain,
               ROUND(AVG(s.wind_speed)::numeric, 2) as wind_speed,
               ROUND(AVG(s.wind_direction)::numeric, 2) as wind_direction,
               ROUND(AVG(s.noise)::numeric, 2) as noise,
               ROUND(AVG(s.pm25)::numeric, 2) as pm25,
               ROUND(AVG(s.pm10)::numeric, 2) as pm10,
               ROUND(AVG(s.tsp)::numeric, 2) as tsp,
               ROUND(AVG(s.carbon_monoxide)::numeric, 2) as carbon_monoxide,
               ROUND(AVG(s.sulfur_dioxide)::numeric, 2) as sulfur_dioxide,
               ROUND(AVG(s.nitrogen_dioxide)::numeric, 2) as nitrogen_dioxide,
               ROUND(AVG(s.ozone)::numeric, 2) as ozone,
               ROUND(AVG(s.lead)::numeric, 2) as lead,
               ROUND(AVG(s.lead_temperature)::numeric, 2) as lead_temperature
        FROM stations st
        JOIN sensor_data s ON st.station_mn = s.station_mn
        WHERE s.data_time >= NOW() - INTERVAL '{interval}'
        GROUP BY st.station_mn, st.station_name
        ORDER BY st.station_mn;
    """


@app.get(
    "/api/air-quality/analytics/1d",
    tags=["Air Quality - Analytics"],
    summary="24-hour average readings per station",
    description="Returns one averaged row per station, aggregated over the last 24 hours.",
    response_model=AQAnalytics1dResponse,
    responses=AUTHED_RESPONSES,
)
def aq_avg_1d(api_key: str = Depends(verify_api_key)):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute(_aq_avg_query("1 day"))
        rows = [_zero_fill_measurements(r) for r in cur.fetchall()]
        return {"range": "24_hours_aggregated_average", "timestamp": format_api_datetime(datetime.now(timezone.utc)), "results": rows}
    except Exception as e:
        logger.error(f"AQ 1d analytics error: {e}")
        raise HTTPException(status_code=500, detail="Internal Analytical Server Error")
    finally:
        release_aq_conn(conn)


def _aq_daily_avg_query(interval: str):
    return f"""
        SELECT st.station_mn, st.station_name,
               time_bucket('1 day', s.data_time) as summary_date,
               ROUND(AVG(s.temperature)::numeric, 2) as temperature,
               ROUND(AVG(s.humidity)::numeric, 2) as humidity,
               ROUND(AVG(s.air_pressure)::numeric, 2) as air_pressure,
               ROUND(AVG(s.rain)::numeric, 2) as rain,
               ROUND(AVG(s.wind_speed)::numeric, 2) as wind_speed,
               ROUND(AVG(s.wind_direction)::numeric, 2) as wind_direction,
               ROUND(AVG(s.noise)::numeric, 2) as noise,
               ROUND(AVG(s.pm25)::numeric, 2) as pm25,
               ROUND(AVG(s.pm10)::numeric, 2) as pm10,
               ROUND(AVG(s.tsp)::numeric, 2) as tsp,
               ROUND(AVG(s.carbon_monoxide)::numeric, 2) as carbon_monoxide,
               ROUND(AVG(s.sulfur_dioxide)::numeric, 2) as sulfur_dioxide,
               ROUND(AVG(s.nitrogen_dioxide)::numeric, 2) as nitrogen_dioxide,
               ROUND(AVG(s.ozone)::numeric, 2) as ozone,
               ROUND(AVG(s.lead)::numeric, 2) as lead,
               ROUND(AVG(s.lead_temperature)::numeric, 2) as lead_temperature
        FROM stations st
        JOIN sensor_data s ON st.station_mn = s.station_mn
        WHERE s.data_time >= NOW() - INTERVAL '{interval}'
        GROUP BY st.station_mn, st.station_name, summary_date
        ORDER BY st.station_mn, summary_date DESC;
    """


@app.get(
    "/api/air-quality/analytics/7d",
    tags=["Air Quality - Analytics"],
    summary="7-day daily average readings per station",
    description="Returns one averaged row per station per day, aggregated over the last 7 days (time-bucketed daily).",
    response_model=AQAnalyticsDailyResponse,
    responses=AUTHED_RESPONSES,
)
def aq_avg_7d(api_key: str = Depends(verify_api_key)):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute(_aq_daily_avg_query("7 days"))
        rows = cur.fetchall()
        for r in rows:
            if r['summary_date']:
                r['summary_date'] = r['summary_date'].strftime("%Y-%m-%d")
            _zero_fill_measurements(r)
        return {"range": "7_days_daily_averages", "results": rows}
    except Exception as e:
        logger.error(f"AQ 7d analytics error: {e}")
        raise HTTPException(status_code=500, detail="Internal Analytical Server Error")
    finally:
        release_aq_conn(conn)


@app.get(
    "/api/air-quality/analytics/30d",
    tags=["Air Quality - Analytics"],
    summary="30-day daily average readings per station",
    description="Returns one averaged row per station per day, aggregated over the last 30 days (time-bucketed daily).",
    response_model=AQAnalyticsDailyResponse,
    responses=AUTHED_RESPONSES,
)
def aq_avg_30d(api_key: str = Depends(verify_api_key)):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute(_aq_daily_avg_query("30 days"))
        rows = cur.fetchall()
        for r in rows:
            if r['summary_date']:
                r['summary_date'] = r['summary_date'].strftime("%Y-%m-%d")
            _zero_fill_measurements(r)
        return {"range": "30_days_daily_averages", "results": rows}
    except Exception as e:
        logger.error(f"AQ 30d analytics error: {e}")
        raise HTTPException(status_code=500, detail="Internal Analytical Server Error")
    finally:
        release_aq_conn(conn)


@app.get(
    "/api/air-quality/stations",
    tags=["Air Quality - Infrastructure"],
    summary="List all registered air quality stations",
    description="Returns the static registry of air quality stations (id, name, location) — not live readings.",
    response_model=AQStationsListResponse,
    responses=AUTHED_RESPONSES,
)
def aq_list_stations(api_key: str = Depends(verify_api_key)):
    conn = get_aq_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("SELECT station_mn, station_name, latitude, longitude, updated_at, maintenance FROM stations ORDER BY station_mn;")
        rows = cur.fetchall()
        for r in rows:
            if r['updated_at']:
                r['updated_at'] = format_api_datetime(r['updated_at'])
        return {"total_registered": len(rows), "stations": rows}
    except Exception as e:
        logger.error(f"AQ stations list error: {e}")
        raise HTTPException(status_code=500, detail="Internal Database Error")
    finally:
        release_aq_conn(conn)


# ----------------------------------------------------------
# SEISMIC ENDPOINTS
# ----------------------------------------------------------
_seismic_maintenance = {"at": float("-inf"), "ids": frozenset()}


def seismic_in_maintenance(station_id) -> bool:
    """seismic_stations (with the maintenance flag) is in IOT_api, not the
    seismic DB, so it can't be joined; cached 10 s so mappers can call it per row."""
    if time.monotonic() - _seismic_maintenance["at"] >= 10:
        conn = None
        try:
            conn = get_api_conn()
            with conn.cursor() as cur:
                cur.execute("SELECT station_id FROM seismic_stations WHERE maintenance")
                _seismic_maintenance["ids"] = frozenset(r[0] for r in cur.fetchall())
            conn.commit()
        except Exception as e:
            if conn:
                conn.rollback()
            if throttled("seismic-maintenance"):
                logger.warning(f"Could not read seismic maintenance flags: {e}")
        finally:
            release_api_conn(conn)
        _seismic_maintenance["at"] = time.monotonic()
    return station_id in _seismic_maintenance["ids"]


def map_seismic_row_to_json(row, now):
    status = "offline"
    last_update_str = None
    if row['time']:
        last_update_utc = row['time'] if row['time'].tzinfo else row['time'].replace(tzinfo=timezone.utc)
        last_update_str = format_api_datetime(last_update_utc)
        if (now - last_update_utc).total_seconds() < 300:
            status = "online"

    return {
        "station_id": row['station_id'],
        "friendly_name": row['station_name'],
        "location": {
            "latitude": row['latitude'],
            "longitude": row['longitude'],
            "elevation_m": row['elevation_m'],
        },
        "status": status,
        "last_update": last_update_str,
        "acceleration": {"x": row['acc_x'], "y": row['acc_y'], "z": row['acc_z']},
        "velocity": {"x": row['vel_x'], "y": row['vel_y'], "z": row['vel_z']},
        "displacement": {"x": row['disp_x'], "y": row['disp_y'], "z": row['disp_z']},
        "graph": {
            "x": row['graph_x'], "y": row['graph_y'], "z": row['graph_z'],
            "scale": row['graph_scale'], "center": row['graph_center'],
        },
        "pga": row['pga'],
        "peis": row['peis'],
        "maintenance": seismic_in_maintenance(row['station_id']),
    }


def map_seismic_graph_row_to_json(row, now):
    """Lighter-weight mapper for the graph-only endpoints — just station
    identity/status plus the graph_* fields, without acc/vel/disp/pga/peis."""
    status = "offline"
    last_update_str = None
    if row['time']:
        last_update_utc = row['time'] if row['time'].tzinfo else row['time'].replace(tzinfo=timezone.utc)
        last_update_str = format_api_datetime(last_update_utc)
        if (now - last_update_utc).total_seconds() < 300:
            status = "online"

    return {
        "station_id": row['station_id'],
        "friendly_name": row['station_name'],
        "status": status,
        "last_update": last_update_str,
        "graph": {
            "x": row['graph_x'], "y": row['graph_y'], "z": row['graph_z'],
            "scale": row['graph_scale'], "center": row['graph_center'],
        },
        "maintenance": seismic_in_maintenance(row['station_id']),
    }


@app.get(
    "/api/seismic/stations/latest",
    tags=["Seismic - Live"],
    summary="Latest reading for every seismic station",
    description="Returns the most recent acceleration/velocity/displacement reading for each seismic station.",
    response_model=SeismicStationsLatestResponse,
    responses=AUTHED_RESPONSES,
)
def seismic_latest_all(api_key: str = Depends(verify_api_key)):
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT DISTINCT ON (station_id)
                station_id, station_name, latitude, longitude, elevation_m, time,
                acc_x, acc_y, acc_z, vel_x, vel_y, vel_z, disp_x, disp_y, disp_z,
                graph_x, graph_y, graph_z, graph_scale, graph_center, pga, peis
            FROM station_metrics
            ORDER BY station_id, time DESC;
        """)
        rows = cur.fetchall()
        now = datetime.now(timezone.utc)
        stations_list = [map_seismic_row_to_json(r, now) for r in rows]
        return {"timestamp": format_api_datetime(now), "total_stations": len(stations_list), "stations": stations_list}
    except Exception as e:
        logger.error(f"Seismic latest error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


@app.get(
    "/api/seismic/stations/{station_id}/latest",
    tags=["Seismic - Live"],
    summary="Latest reading for one seismic station",
    description="Returns the most recent reading for a single seismic station, identified by its station_id.",
    response_model=SeismicStationLatestResponse,
    responses=AUTHED_LOOKUP_RESPONSES,
)
def seismic_latest_station(
    station_id: str = ApiPath(..., description="Seismic station identifier, e.g. 'STN-001'."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT station_id, station_name, latitude, longitude, elevation_m, time,
                   acc_x, acc_y, acc_z, vel_x, vel_y, vel_z, disp_x, disp_y, disp_z,
                   graph_x, graph_y, graph_z, graph_scale, graph_center, pga, peis
            FROM station_metrics
            WHERE station_id = %s
            ORDER BY time DESC LIMIT 1;
        """, (station_id,))
        row = cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
        now = datetime.now(timezone.utc)
        return {"timestamp": format_api_datetime(now), "station": map_seismic_row_to_json(row, now)}
    except HTTPException:
        raise
    except Exception as e:
        logger.error(f"Seismic single station error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


@app.get(
    "/api/seismic/graph/latest",
    tags=["Seismic - Live"],
    summary="Latest graph data for every seismic station",
    description="Returns just the waveform/graph fields (graph_x, graph_y, graph_z, graph_scale, graph_center) for each seismic station's most recent reading — a lighter payload than /api/seismic/stations/latest for clients that only render the live graph.",
    response_model=SeismicGraphAllResponse,
    responses=AUTHED_RESPONSES,
)
def seismic_graph_latest_all(api_key: str = Depends(verify_api_key)):
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT DISTINCT ON (station_id)
                station_id, station_name, time,
                graph_x, graph_y, graph_z, graph_scale, graph_center
            FROM station_metrics
            ORDER BY station_id, time DESC;
        """)
        rows = cur.fetchall()
        now = datetime.now(timezone.utc)
        stations_list = [map_seismic_graph_row_to_json(r, now) for r in rows]
        return {"timestamp": format_api_datetime(now), "total_stations": len(stations_list), "stations": stations_list}
    except Exception as e:
        logger.error(f"Seismic graph latest (all stations) error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


@app.get(
    "/api/seismic/stations/{station_id}/graph/latest",
    tags=["Seismic - Live"],
    summary="Latest graph data for one seismic station",
    description="Returns just the waveform/graph fields for a single station's most recent reading, identified by its station_id.",
    response_model=SeismicStationGraphResponse,
    responses=AUTHED_LOOKUP_RESPONSES,
)
def seismic_graph_latest_station(
    station_id: str = ApiPath(..., description="Seismic station identifier, e.g. 'STN-001'."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT station_id, station_name, time,
                   graph_x, graph_y, graph_z, graph_scale, graph_center
            FROM station_metrics
            WHERE station_id = %s
            ORDER BY time DESC LIMIT 1;
        """, (station_id,))
        row = cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
        now = datetime.now(timezone.utc)
        return {"timestamp": format_api_datetime(now), "station": map_seismic_graph_row_to_json(row, now)}
    except HTTPException:
        raise
    except Exception as e:
        logger.error(f"Seismic graph latest (single station) error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


@app.get(
    "/api/seismic/stations/{station_id}/history",
    tags=["Seismic - History"],
    summary="Raw reading history for one seismic station",
    description="Returns every raw telemetry reading for a station within the lookback window, ordered oldest to newest.",
    response_model=SeismicHistoryResponse,
    responses=AUTHED_RESPONSES,
)
def seismic_station_history(
    station_id: str = ApiPath(..., description="Seismic station identifier, e.g. 'STN-001'."),
    hours: int = Query(1, ge=1, le=24, description="Lookback window in hours. Minimum 1, maximum 24."),
    api_key: str = Depends(verify_api_key),
):
    """Raw readings for a station over the last N hours (default 1, max 24)."""
    hours = max(1, min(hours, 24))
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT time, acc_x, acc_y, acc_z, vel_x, vel_y, vel_z,
                   disp_x, disp_y, disp_z, pga, peis
            FROM station_metrics
            WHERE station_id = %s AND time >= NOW() - (%s || ' hours')::interval
            ORDER BY time ASC;
        """, (station_id, hours))
        rows = cur.fetchall()
        for r in rows:
            if r['time']:
                r['time'] = format_api_datetime(r['time'])
        return {"station_id": station_id, "hours": hours, "readings": rows}
    except Exception as e:
        logger.error(f"Seismic history error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


@app.get(
    "/api/seismic/events",
    tags=["Seismic - Events"],
    summary="Seismic readings flagged as events",
    description="Returns readings where the PEIS intensity value meets or exceeds min_peis, within the lookback window.",
    response_model=SeismicEventsResponse,
    responses=AUTHED_RESPONSES,
)
def seismic_events(
    min_peis: int = Query(1, ge=0, description="Minimum PEIS intensity value to include (readings with peis >= this value)."),
    hours: int = Query(24, ge=1, le=168, description="Lookback window in hours. Minimum 1, maximum 168 (7 days)."),
    api_key: str = Depends(verify_api_key),
):
    """Readings flagged as seismic events (PEIS >= min_peis) within the lookback window."""
    hours = max(1, min(hours, 168))
    conn = get_seismic_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("""
            SELECT time, station_id, station_name, latitude, longitude, pga, peis
            FROM station_metrics
            WHERE peis >= %s AND time >= NOW() - (%s || ' hours')::interval
            ORDER BY time DESC;
        """, (min_peis, hours))
        rows = cur.fetchall()
        for r in rows:
            if r['time']:
                r['time'] = format_api_datetime(r['time'])
        return {"min_peis": min_peis, "hours": hours, "total_events": len(rows), "events": rows}
    except Exception as e:
        logger.error(f"Seismic events error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_seismic_conn(conn)


# ----------------------------------------------------------
# Water level
# ----------------------------------------------------------
@app.get(
    "/api/water-level/stations/latest",
    tags=["Water Level - Live"],
    summary="Latest reading for every water level station",
    description="Returns each enabled water level station with its most recent reading (water level, distance, battery) and status.",
    response_model=WaterLevelStationsLatestResponse,
    responses=AUTHED_RESPONSES,
)
def water_level_latest_all(api_key: str = Depends(verify_api_key)):
    conn = get_water_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute(WATER_LATEST_SQL.format(extra=""))
        now = datetime.now(timezone.utc)
        stations_list = [map_water_station_to_json(r, now) for r in cur.fetchall()]
        return {"timestamp": format_api_datetime(now), "total_stations": len(stations_list), "stations": stations_list}
    except psycopg2.errors.UndefinedTable:
        conn.rollback()
        return {"timestamp": format_api_datetime(datetime.now(timezone.utc)), "total_stations": 0, "stations": []}
    except Exception as e:
        logger.error(f"Water level latest error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_water_conn(conn)


@app.get(
    "/api/water-level/stations/{station_mn}/latest",
    tags=["Water Level - Live"],
    summary="Latest reading for one water level station",
    description="Returns the most recent reading and status for one water level station, by its station_mn.",
    response_model=WaterLevelStationLatestResponse,
    responses=AUTHED_LOOKUP_RESPONSES,
)
def water_level_latest_station(
    station_mn: str = ApiPath(..., description="Water level station code, e.g. 'WLS001'."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_water_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute(WATER_LATEST_SQL.format(extra="AND s.station_mn = %s"), (station_mn,))
        row = cur.fetchone()
        if not row:
            raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
        now = datetime.now(timezone.utc)
        return {"timestamp": format_api_datetime(now), "station": map_water_station_to_json(row, now)}
    except HTTPException:
        raise
    except psycopg2.errors.UndefinedTable:
        conn.rollback()
        raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
    except Exception as e:
        logger.error(f"Water level single station error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_water_conn(conn)


@app.get(
    "/api/water-level/stations/{station_mn}/history",
    tags=["Water Level - History"],
    summary="Readings from one water level station",
    description="Returns the station's readings from the last `hours` hours (default 24, up to 720), oldest first.",
    response_model=WaterLevelHistoryResponse,
    responses=AUTHED_LOOKUP_RESPONSES,
)
def water_level_history(
    station_mn: str = ApiPath(..., description="Water level station code, e.g. 'WLS001'."),
    hours: int = Query(24, ge=1, le=720, description="How many hours back to return."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_water_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        cur.execute("SELECT 1 FROM stations WHERE station_mn = %s AND deleted_at IS NULL", (station_mn,))
        if not cur.fetchone():
            raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
        cur.execute("""
            SELECT d.recorded_at, d.water_level, d.battery_voltage, d.temperature,
                   (to_jsonb(d) ->> 'distance')::double precision AS distance
            FROM sensor_data d
            WHERE d.station_mn = %s AND d.recorded_at > NOW() - make_interval(hours => %s)
            ORDER BY d.recorded_at
            LIMIT 5000
        """, (station_mn, hours))
        readings = [{
            "recorded_at": format_api_datetime(r["recorded_at"]),
            "water_level_m": _num(r["water_level"]),
            "distance_m": _num(r["distance"]),
            "battery_v": _num(r["battery_voltage"], 2),
            "temperature_c": _num(r["temperature"], 1),
        } for r in cur.fetchall()]
        return {"station_mn": station_mn, "hours": hours, "total_readings": len(readings), "readings": readings}
    except HTTPException:
        raise
    except psycopg2.errors.UndefinedTable:
        conn.rollback()
        raise HTTPException(status_code=404, detail="Station Identifier not found in database records.")
    except Exception as e:
        logger.error(f"Water level history error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_water_conn(conn)


# ----------------------------------------------------------
# SYSTEM LOGS
# ----------------------------------------------------------
@app.get(
    "/api/system/logs",
    tags=["System"],
    summary="Query centralized service logs",
    description=(
        "Returns log records written by air_quality_ingest, seismic_mqtt, and api_server "
        "into the shared `service_logs` table."
    ),
    response_model=ServiceLogsResponse,
    responses=AUTHED_RESPONSES,
)
def system_logs(
    service: Optional[str] = Query(None, description="Filter to one service: air_quality_ingest, seismic_mqtt, or api_server."),
    level: Optional[str] = Query(None, description="Filter to one log level: INFO, WARNING, ERROR, CRITICAL."),
    hours: int = Query(24, ge=1, le=168, description="Lookback window in hours. Minimum 1, maximum 168 (7 days)."),
    limit: int = Query(200, ge=1, le=1000, description="Max rows to return."),
    api_key: str = Depends(verify_api_key),
):
    conn = get_log_conn()
    try:
        cur = conn.cursor(cursor_factory=RealDictCursor)
        clauses = ["created_at >= NOW() - (%s || ' hours')::interval"]
        params: list = [hours]
        if service:
            clauses.append("service = %s")
            params.append(service)
        if level:
            clauses.append("level = %s")
            params.append(level.upper())
        where = " AND ".join(clauses)
        params.append(limit)
        cur.execute(f"""
            SELECT created_at, service, level, logger_name, thread_name, message
            FROM service_logs
            WHERE {where}
            ORDER BY created_at DESC
            LIMIT %s;
        """, params)
        rows = cur.fetchall()
        for r in rows:
            if r['created_at']:
                r['created_at'] = format_api_datetime(r['created_at'])
        return {"total": len(rows), "logs": rows}
    except Exception as e:
        logger.error(f"System logs query error: {e}")
        raise HTTPException(status_code=500, detail="Internal Server Error")
    finally:
        release_log_conn(conn)


# ----------------------------------------------------------
# SYSTEM STATUS
# ----------------------------------------------------------
@app.get(
    "/api/system/status",
    tags=["System"],
    summary="API health check",
    description="Returns overall API status and whether each database connection pool is initialized. No API key required.",
    response_model=SystemStatusResponse,
    responses=VALIDATION_RESPONSES,
)
def system_health_check():
    return {
        "status": "operational",
        "timestamp": format_api_datetime(datetime.now(timezone.utc)),
        "subsystems": {
            "air_quality_db_pool": "initialized" if _aq_pool else "not initialized",
            "seismic_db_pool": "initialized" if _seismic_pool else "not initialized",
            "api_db_pool": "initialized" if _api_pool else "not initialized",
            "water_level_db_pool": "initialized" if _water_pool else "not initialized",
        },
    }


if __name__ == "__main__":
    initialize_pools()
    initialize_api_keys_table()
    initialize_ip_allowlist_table()
    logger.info(f"Monitoring API starting on {API_BIND_HOST}:{API_PORT}")
    # ws="none": the API has no WebSocket routes. Loading uvicorn's WebSocket
    # support imports `websockets`, and a pip uvicorn with Ubuntu's older apt
    # websockets crashes at startup ("cannot import name 'ServerProtocol").
    uvicorn.run(app, host=API_BIND_HOST, port=API_PORT, log_level="warning", ws="none")