"""
Orthanc Python Plugin — SIMRS Khanza Radiology Integration (Peak-Traffic Hardened)
==================================================================================
Features:
  1. Dynamic Modality Worklist (C-FIND) — serves MWL answers from SIMRS DB
     with TTL-cached institution & modality mappings and configurable lookback.
  2. Fast-Path Pre-Store Tag Alignment (ReceivedInstanceCallback) — uses
     stop_before_pixels=True and unambiguous modality-aware SIMRS lookup cache.
     Enforces hard disk backpressure before PostgreSQL/storage corruption.
  3. Priority SQLite WAL Preview Sync Queue (OnStoredInstance) — enqueues
     physical modality instances in <2 ms and processes 1:1 PNG preview uploads
     to SIMRS webapps (service.php) via 3 bounded worker threads with JSON
     contract parsing, delayed-exam retry, and crash recovery.
  4. REST Hook (/simrs-sync/enqueue-study) — lets dicom-converter-api enqueue
     reconciled studies after /studies/{id}/modify.
"""

import base64
import datetime
import hashlib
import json
import logging
import os
import random
import shutil
import sqlite3
import sys
import threading
import time
import urllib.error
import urllib.request
from io import BytesIO

import pymysql
from dbutils.pooled_db import PooledDB

import orthanc

try:
    import pydicom
    HAS_PYDICOM = True
except ImportError:
    HAS_PYDICOM = False


# =========================================================================
#  Section 1: Logging, Env Validation & Utilities
# =========================================================================

logger = logging.getLogger("orthanc-mwl")
logger.setLevel(logging.INFO)
if not logger.handlers:
    _handler = logging.StreamHandler(sys.stdout)
    _handler.setFormatter(logging.Formatter(
        "%(asctime)s - %(name)s - %(levelname)s - %(message)s"
    ))
    logger.addHandler(_handler)


def _env(key, default=""):
    """Read an environment variable, stripping stray quotes from .env files."""
    raw = os.environ.get(key)
    if raw is None:
        return default
    return raw.strip().strip('"').strip("'")


REQUIRED_ENV_VARS = (
    "DB_HOST",
    "DB_USER",
    "DB_PASS",
    "DB_NAME",
    "ORTHANC_WEB_USER",
    "ORTHANC_WEB_PASS",
    "SIMRS_WEBAPPS_URL",
    "SIMRS_WEBAPPS_USER",
    "SIMRS_WEBAPPS_PASS",
)


def is_preview_upload_enabled():
    """Return True when automatic preview upload to SIMRS webapps is enabled."""
    return _env("SIMRS_PREVIEW_UPLOAD_ENABLED", "true").lower() in ("1", "true", "yes", "on")


def validate_required_env():
    """Fail fast if any required credential or connection env var is missing."""
    if _env("ORTHANC_SKIP_ENV_CHECK") == "1":
        return
    required = list(REQUIRED_ENV_VARS)
    if not is_preview_upload_enabled():
        required = [k for k in required if not k.startswith("SIMRS_WEBAPPS_")]
    missing = [k for k in required if not _env(k)]
    if missing:
        msg = f"Missing required environment variable(s): {', '.join(missing)}"
        logger.critical(msg)
        raise RuntimeError(msg)


# =========================================================================
#  Section 2: Thread-Safe TTL Cache & Disk Backpressure Guard
# =========================================================================

class _TTLCache:
    """Bounded thread-safe in-memory TTL cache."""

    def __init__(self, maxsize=1024):
        self._data = {}
        self._lock = threading.Lock()
        self._maxsize = maxsize

    def get(self, key):
        now = time.monotonic()
        with self._lock:
            entry = self._data.get(key)
            if entry is None:
                return None
            expires_at, val = entry
            if now >= expires_at:
                del self._data[key]
                return None
            return val

    def set(self, key, val, ttl_sec):
        if val is None:
            return
        expires_at = time.monotonic() + ttl_sec
        with self._lock:
            if len(self._data) >= self._maxsize:
                # Evict oldest expired entries first, then oldest key
                now = time.monotonic()
                expired = [k for k, (exp, _) in self._data.items() if now >= exp]
                for k in expired:
                    del self._data[k]
                if len(self._data) >= self._maxsize:
                    oldest_key = next(iter(self._data))
                    del self._data[oldest_key]
            self._data[key] = (expires_at, val)


_setting_cache = _TTLCache(maxsize=8)
_modality_map_cache = _TTLCache(maxsize=8)
_exam_cache = _TTLCache(maxsize=1024)

_last_disk_warn_ts = 0.0
_disk_warn_lock = threading.Lock()


def check_disk_pressure(storage_path=None):
    """
    Check available disk space on Orthanc storage path.
    Returns (is_critical: bool, free_gb: float, free_pct: float).
    """
    path = storage_path or _env("ORTHANC_STORAGE_PATH", "/var/lib/orthanc/db")
    if not os.path.exists(path):
        path = "/"
    usage = shutil.disk_usage(path)
    free_gb = usage.free / (1024 ** 3)
    free_pct = (usage.free / usage.total) * 100.0 if usage.total > 0 else 100.0

    min_pct = float(_env("MIN_FREE_DISK_PCT", "5") or "5")
    min_gb = float(_env("MIN_FREE_DISK_GB", "2") or "2")
    is_critical = (free_pct < min_pct) or (free_gb < min_gb)

    if is_critical or free_pct < 15.0:
        global _last_disk_warn_ts
        now = time.monotonic()
        with _disk_warn_lock:
            if now - _last_disk_warn_ts >= 60.0:
                _last_disk_warn_ts = now
                level = logger.critical if is_critical else logger.warning
                level(
                    f"[DiskGuard] Low disk on {path}: {free_gb:.2f} GB free ({free_pct:.1f}%). "
                    f"Threshold critical=<{min_pct}% or <{min_gb} GB."
                )
    return is_critical, free_gb, free_pct


# =========================================================================
#  Section 3: SIMRS Database Pool & Metadata Helpers
# =========================================================================

DB_POOL = None
_DB_POOL_LOCK = threading.Lock()


def get_db_pool():
    """Lazy-initialise a thread-safe MariaDB connection pool with strict timeouts."""
    global DB_POOL
    if DB_POOL is None:
        with _DB_POOL_LOCK:
            if DB_POOL is None:
                host = _env("DB_HOST")
                port = int(_env("DB_PORT", "3306") or "3306")
                user = _env("DB_USER")
                password = _env("DB_PASS")
                db = _env("DB_NAME", "sik")
                logger.info(f"Initialising SIMRS MariaDB pool -> {user}@{host}:{port}/{db}")
                DB_POOL = PooledDB(
                    creator=pymysql,
                    mincached=2,
                    maxcached=6,
                    maxconnections=15,
                    blocking=True,
                    host=host,
                    port=port,
                    user=user,
                    password=password,
                    database=db,
                    charset="utf8mb4",
                    connect_timeout=3,
                    read_timeout=5,
                    write_timeout=5,
                    cursorclass=pymysql.cursors.DictCursor,
                )
    return DB_POOL


def dicom_sanitize(s):
    """ASCII-only, uppercase, stripped — safe for DICOM VR."""
    if not s:
        return ""
    return "".join(c for c in str(s) if ord(c) < 128).strip().upper()


def map_sex(jk):
    """SIMRS gender code -> DICOM PatientSex (M / F / O)."""
    if not jk:
        return "O"
    u = jk.strip().upper()
    if u in ("L", "MALE", "M"):
        return "M"
    if u in ("P", "FEMALE", "F"):
        return "F"
    return "O"


def build_acsn(noorder, kd_jenis_prw):
    """Build a deterministic AccessionNumber from SIMRS order+procedure codes."""
    raw = str(noorder) if noorder else ""
    stripped = raw[2:] if raw.startswith("PR") else raw
    kd = str(kd_jenis_prw) if kd_jenis_prw else ""
    return "".join(
        c for c in (stripped + kd) if c.isalnum() or c in ("_", "-")
    ).strip()


def generate_dicom_uid(patient_id, accession_number):
    """Deterministic Study Instance UID (2.25 root, MD5-based)."""
    source = f"PATIENT:{patient_id.strip()}|ACCESSION:{accession_number.strip()}"
    b = bytearray(hashlib.md5(source.encode("utf-8")).digest())
    b[6] = (b[6] & 0x0F) | 0x30
    b[8] = (b[8] & 0x3F) | 0x80
    return f"2.25.{int.from_bytes(b, 'big', signed=False)}"


def format_study_time(jam_value):
    """Convert HH:MM:SS or timedelta to DICOM StudyTime HHMMSS."""
    if not jam_value:
        return "000000"
    parts = str(jam_value).split(":")
    if len(parts) >= 2:
        return f"{parts[0]:0>2}{parts[1]:0>2}00"
    return "000000"


def format_study_date(date_value):
    """Convert date/datetime/string to DICOM StudyDate YYYYMMDD."""
    if isinstance(date_value, (datetime.date, datetime.datetime)):
        return date_value.strftime("%Y%m%d")
    if date_value:
        return str(date_value).replace("-", "")
    return datetime.date.today().strftime("%Y%m%d")


def format_birth_date(tgl_lahir):
    """Convert birth-date to DICOM PatientBirthDate YYYYMMDD."""
    if isinstance(tgl_lahir, (datetime.date, datetime.datetime)):
        return tgl_lahir.strftime("%Y%m%d")
    if tgl_lahir:
        return str(tgl_lahir).replace("-", "")
    return ""


def get_institution_name():
    """Fetch nama_instansi from SIMRS setting table with 1-hour TTL cache."""
    cached = _setting_cache.get("nama_instansi")
    if cached is not None:
        return cached
    inst_name = "SIMRS KHANZA"
    try:
        conn = get_db_pool().connection()
        try:
            with conn.cursor() as cur:
                cur.execute("SELECT nama_instansi FROM setting LIMIT 1")
                row = cur.fetchone()
                if row and row.get("nama_instansi"):
                    inst_name = str(row["nama_instansi"]).strip()
                    _setting_cache.set("nama_instansi", inst_name, ttl_sec=3600)
        finally:
            conn.close()
    except Exception as e:
        logger.debug(f"Failed to query setting.nama_instansi: {e}")
    return inst_name


def get_modality_map():
    """Bulk-load kd_jenis_prw -> modality map with 10-minute TTL cache."""
    cached = _modality_map_cache.get("map")
    if cached is not None:
        return cached
    mapping = {}
    try:
        conn = get_db_pool().connection()
        try:
            with conn.cursor() as cur:
                cur.execute(
                    "SELECT kd_jenis_prw, modality FROM satu_sehat_mapping_radiologi "
                    "WHERE modality IS NOT NULL AND modality != ''"
                )
                for row in cur.fetchall():
                    kd = row.get("kd_jenis_prw")
                    mod = row.get("modality")
                    if kd and mod:
                        mapping[str(kd).strip()] = str(mod).strip().upper()
                _modality_map_cache.set("map", mapping, ttl_sec=600)
        finally:
            conn.close()
    except Exception as e:
        logger.debug(f"DB modality bulk load error: {e}")
    return mapping


def resolve_modality(kd_jenis_prw):
    """Resolve DICOM Modality code for a given procedure code using TTL-cached map."""
    if not kd_jenis_prw:
        return "CR"
    mapping = get_modality_map()
    return mapping.get(str(kd_jenis_prw).strip(), "CR")


_DEFAULT_AET_MAP = {
    "CR": "CR_STATION",
    "DX": "DX_STATION",
    "CT": "CT_STATION",
    "MR": "MR_STATION",
    "US": "USG_STATION",
    "MG": "MG_STATION",
    "RF": "RF_STATION",
}


def get_ae_title(kd_jenis_prw, modality, fallback_aet):
    """Resolve Scheduled Station AE Title for a procedure."""
    if modality:
        mod_upper = modality.strip().upper()
        if mod_upper in _DEFAULT_AET_MAP:
            return _DEFAULT_AET_MAP[mod_upper]
    return fallback_aet


def call_orthanc_http(path, data=None, method="GET"):
    """
    HTTP request to Orthanc on 127.0.0.1 (loopback).
    Uses configured ORTHANC_WEB_USER/ORTHANC_WEB_PASS without insecure fallbacks.
    """
    port = _env("ORTHANC_HTTP_PORT", "8042")
    user = _env("ORTHANC_WEB_USER")
    pwd = _env("ORTHANC_WEB_PASS")
    if not user or not pwd:
        raise RuntimeError("ORTHANC_WEB_USER / ORTHANC_WEB_PASS not configured")
    url = f"http://127.0.0.1:{port}{path}"

    b64 = base64.b64encode(f"{user}:{pwd}".encode()).decode()
    headers = {"Authorization": f"Basic {b64}"}
    body_bytes = None
    if data is not None:
        headers["Content-Type"] = "application/json"
        body_bytes = (
            json.dumps(data).encode() if isinstance(data, (dict, list)) else data
        )
    req = urllib.request.Request(url, data=body_bytes, headers=headers, method=method)
    with urllib.request.urlopen(req, timeout=15) as resp:
        return resp.status, resp.read()


# =========================================================================
#  Section 4: Modality-Aware SIMRS Exam Lookup (No Blind LIMIT 1)
# =========================================================================

def _filter_exam_candidates(rows, modality, acsn=None):
    """
    Filter candidate SIMRS rows by AccessionNumber (if given) or Modality.
    Returns (selected_row_or_None, status: 'unique' | 'none' | 'ambiguous').
    """
    if not rows:
        return None, "none"

    if acsn:
        acsn_up = acsn.strip().upper()
        exact = [
            r for r in rows
            if build_acsn(r.get("noorder", ""), r.get("kd_jenis_prw", "")).upper() == acsn_up
        ]
        if len(exact) == 1:
            return exact[0], "unique"
        if len(exact) > 1:
            return exact[0], "unique"

    if modality:
        mod_up = modality.strip().upper()
        mod_matches = [
            r for r in rows
            if resolve_modality(r.get("kd_jenis_prw")).upper() == mod_up
        ]
        if len(mod_matches) == 1:
            return mod_matches[0], "unique"
        if len(mod_matches) > 1:
            return None, "ambiguous"
        return None, "none"

    if len(rows) == 1:
        return rows[0], "unique"
    return None, "ambiguous"


def find_simrs_exam_detailed(patient_id, study_date, modality=None, acsn=None, require_performed=False):
    """
    Query SIMRS DB for matching radiology exam.
    Returns (matched_exam_dict_or_None, inst_name, match_status).
    Only caches positive unambiguous hits keyed by (patient_id, study_date, modality, acsn, require_performed).
    """
    inst_name = get_institution_name()
    mod_key = (modality or "").strip().upper()
    acsn_key = (acsn or "").strip().upper()
    cache_key = (patient_id.strip(), str(study_date).strip(), mod_key, acsn_key, bool(require_performed))
    cached = _exam_cache.get(cache_key)
    if cached is not None:
        return dict(cached), inst_name, "unique"

    conn = get_db_pool().connection()
    try:
        with conn.cursor() as cur:
            # Tier 1: periksa_radiologi (completed / registered exam)
            cur.execute("""
                SELECT p.no_rawat, p.tgl_periksa, p.jam,
                       r.no_rkm_medis, ps.nm_pasien, ps.tgl_lahir, ps.jk,
                       p.kd_jenis_prw, jpr.nm_perawatan, d.nm_dokter,
                       pr.noorder, pr.diagnosa_klinis, pl.nm_poli
                FROM periksa_radiologi p
                JOIN reg_periksa r     ON p.no_rawat = r.no_rawat
                JOIN pasien ps         ON r.no_rkm_medis = ps.no_rkm_medis
                LEFT JOIN jns_perawatan_radiologi jpr ON p.kd_jenis_prw = jpr.kd_jenis_prw
                LEFT JOIN dokter d     ON p.kd_dokter = d.kd_dokter
                LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
                LEFT JOIN permintaan_radiologi pr
                          ON p.no_rawat = pr.no_rawat AND p.tgl_periksa = pr.tgl_hasil
                WHERE r.no_rkm_medis = %s AND p.tgl_periksa = %s
                ORDER BY p.jam DESC LIMIT 10
            """, (patient_id, study_date))
            tier1_rows = cur.fetchall()
            matched, status = _filter_exam_candidates(tier1_rows, modality, acsn=acsn)

            # Tier 2: permintaan_radiologi (only when periksa_radiologi not strictly required)
            if status == "none" and not require_performed:
                cur.execute("""
                    SELECT pr.no_rawat,
                           pr.tgl_permintaan AS tgl_periksa,
                           pr.jam_permintaan AS jam,
                           r.no_rkm_medis, ps.nm_pasien, ps.tgl_lahir, ps.jk,
                           ppr.kd_jenis_prw, jpr.nm_perawatan, d.nm_dokter,
                           pr.noorder, pr.diagnosa_klinis, pl.nm_poli
                    FROM permintaan_radiologi pr
                    JOIN reg_periksa r     ON pr.no_rawat = r.no_rawat
                    JOIN pasien ps         ON r.no_rkm_medis = ps.no_rkm_medis
                    LEFT JOIN permintaan_pemeriksaan_radiologi ppr ON pr.noorder = ppr.noorder
                    LEFT JOIN jns_perawatan_radiologi jpr ON ppr.kd_jenis_prw = jpr.kd_jenis_prw
                    LEFT JOIN dokter d     ON pr.dokter_perujuk = d.kd_dokter
                    LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
                    WHERE r.no_rkm_medis = %s AND pr.tgl_permintaan = %s
                    ORDER BY pr.jam_permintaan DESC LIMIT 10
                """, (patient_id, study_date))
                tier2_rows = cur.fetchall()
                matched, status = _filter_exam_candidates(tier2_rows, modality, acsn=acsn)
    finally:
        conn.close()

    if status == "unique" and matched:
        _exam_cache.set(cache_key, dict(matched), ttl_sec=60)
    return matched, inst_name, status


def find_simrs_exam(patient_id, study_date, modality=None):
    """Compatibility wrapper returning (matched_or_None, inst_name)."""
    matched, inst_name, _ = find_simrs_exam_detailed(patient_id, study_date, modality=modality)
    return matched, inst_name


# =========================================================================
#  Section 5: Modality Worklist (C-FIND)
# =========================================================================

def _parse_worklist_query(query):
    """
    Parse incoming Orthanc WorklistQuery into a simplified dict.
    Orthanc Python SDK WorklistGetDicomQuery() returns raw DICOM bytes (with 128-byte
    preamble + DICM), while some versions/mocks return JSON. Handle both cleanly.
    """
    query_json = {}
    raw = None
    if hasattr(query, "WorklistGetDicomQuery"):
        raw = query.WorklistGetDicomQuery()
    elif hasattr(query, "GetDicomAsJson"):
        raw = query.GetDicomAsJson()

    if not raw:
        return query_json

    if isinstance(raw, (bytes, bytearray)):
        stripped = raw.lstrip()
        if stripped.startswith(b"{"):
            return json.loads(stripped.decode("utf-8"))
        if HAS_PYDICOM:
            ds = pydicom.dcmread(BytesIO(raw), force=True)
            if getattr(ds, "PatientID", None):
                query_json["PatientID"] = str(ds.PatientID)
            if getattr(ds, "AccessionNumber", None):
                query_json["AccessionNumber"] = str(ds.AccessionNumber)
            sps = getattr(ds, "ScheduledProcedureStepSequence", None)
            if sps and len(sps) > 0 and getattr(sps[0], "Modality", None):
                query_json["ScheduledProcedureStepSequence"] = [{"Modality": str(sps[0].Modality)}]
        return query_json

    if isinstance(raw, str):
        return json.loads(raw)
    return query_json


def OnWorklist(answers, query, issuerAet, calledAet):
    """
    C-FIND callback. Queries SIMRS DB for pending radiology orders
    with configurable lookback (MWL_LOOKBACK_DAYS, default 3) and cached maps.
    """
    start = time.time()
    logger.info(f"C-FIND request from {issuerAet}")

    query_json = {}
    try:
        query_json = _parse_worklist_query(query)
        logger.debug(f"Query tags: {json.dumps(query_json)}")
    except Exception as e:
        logger.error(f"Error parsing C-FIND query: {e}")

    lookback_days = int(_env("MWL_LOOKBACK_DAYS", "3") or "3")
    params = [lookback_days]
    sql = """
        SELECT p.noorder, p.no_rawat, r.no_rkm_medis, ps.nm_pasien,
               ps.tgl_lahir, ps.jk,
               j.kd_jenis_prw, j.nm_perawatan,
               COALESCE(px.tgl_periksa, p.tgl_permintaan) AS tgl_periksa,
               IF(COALESCE(px.jam, p.jam_permintaan)='00:00:00', '', COALESCE(px.jam, p.jam_permintaan)) AS jam_periksa,
               p.dokter_perujuk, d.nm_dokter,
               pl.nm_poli, p.diagnosa_klinis
        FROM permintaan_radiologi p
        INNER JOIN reg_periksa r ON p.no_rawat = r.no_rawat
        INNER JOIN pasien ps ON r.no_rkm_medis = ps.no_rkm_medis
        INNER JOIN permintaan_pemeriksaan_radiologi pr ON p.noorder = pr.noorder
        INNER JOIN jns_perawatan_radiologi j ON j.kd_jenis_prw = pr.kd_jenis_prw
        LEFT JOIN dokter d ON p.dokter_perujuk = d.kd_dokter
        LEFT JOIN poliklinik pl ON r.kd_poli = pl.kd_poli
        LEFT JOIN periksa_radiologi px ON p.no_rawat = px.no_rawat AND j.kd_jenis_prw = px.kd_jenis_prw AND p.tgl_hasil = px.tgl_periksa
        WHERE p.tgl_permintaan >= CURDATE() - INTERVAL %s DAY
    """

    if query_json.get("PatientID"):
        q_pid = query_json["PatientID"].replace("*", "").strip()
        if q_pid:
            sql += " AND r.no_rkm_medis LIKE %s"
            params.append(f"%{q_pid}%")

    if query_json.get("AccessionNumber"):
        q_acsn = query_json["AccessionNumber"].replace("*", "").strip()
        if q_acsn:
            sql += " AND p.noorder LIKE %s"
            params.append(f"%{q_acsn}%")

    q_modality = ""
    sps_seq = query_json.get("ScheduledProcedureStepSequence")
    if isinstance(sps_seq, list) and sps_seq:
        q_modality = sps_seq[0].get("Modality", "").replace("*", "").strip().upper()

    sql += " ORDER BY p.tgl_permintaan DESC, p.jam_permintaan DESC LIMIT 100"

    conn = None
    try:
        inst_name = dicom_sanitize(get_institution_name())
        modality_map = get_modality_map()
        conn = get_db_pool().connection()
        with conn.cursor() as cursor:
            cursor.execute(sql, params)
            rows = cursor.fetchall()
            logger.info(f"MWL fetched {len(rows)} rows in {time.time() - start:.3f}s")

            for row in rows:
                kd_jenis_prw = row["kd_jenis_prw"]
                modality = modality_map.get(str(kd_jenis_prw).strip(), "CR")
                if q_modality and q_modality != modality:
                    continue

                patient_id = row["no_rkm_medis"].strip()
                acsn = build_acsn(row.get("noorder", ""), kd_jenis_prw)
                ae_title = get_ae_title(kd_jenis_prw, modality, calledAet)
                study_uid = generate_dicom_uid(patient_id, acsn)
                study_date = format_study_date(row["tgl_periksa"])
                study_time = format_study_time(row["jam_periksa"])
                physician = dicom_sanitize(row.get("nm_dokter", ""))
                procedure_desc = dicom_sanitize(row.get("nm_perawatan", ""))
                clinical_diag = dicom_sanitize(row.get("diagnosa_klinis", ""))

                dicom_tags = {
                    "SpecificCharacterSet": "ISO_IR 192",
                    "AccessionNumber": acsn,
                    "InstitutionName": inst_name,
                    "ReferringPhysicianName": physician,
                    "RequestingPhysician": physician,
                    "PatientName": dicom_sanitize(row.get("nm_pasien", "")),
                    "PatientID": patient_id,
                    "PatientBirthDate": format_birth_date(row.get("tgl_lahir")),
                    "PatientSex": map_sex(row.get("jk")),
                    "StudyInstanceUID": study_uid,
                    "StudyDate": study_date,
                    "StudyTime": study_time,
                    "RequestedProcedureDescription": procedure_desc,
                    "RequestedProcedureID": acsn,
                    "ReasonForTheRequestedProcedure": clinical_diag,
                    "RequestedProcedurePriority": "ROUTINE",
                    "ScheduledProcedureStepSequence": [{
                        "Modality": modality,
                        "ScheduledStationAETitle": ae_title,
                        "ScheduledProcedureStepStartDate": study_date,
                        "ScheduledProcedureStepStartTime": study_time,
                        "ScheduledPerformingPhysicianName": physician,
                        "ScheduledProcedureStepDescription": procedure_desc,
                        "ScheduledProcedureStepID": acsn,
                        "ScheduledStationName": "RADIOLOGI",
                        "CommentsOnTheScheduledProcedureStep": clinical_diag,
                    }],
                }

                try:
                    dicom_bytes = orthanc.CreateDicom(json.dumps(dicom_tags), None, 0)
                    answers.WorklistAddAnswer(query, dicom_bytes)
                except Exception as ex:
                    logger.error(f"Error emitting worklist answer for {acsn}: {ex}")

    except Exception as e:
        logger.error(f"Exception in worklist query: {e}")
    finally:
        if conn:
            conn.close()

    logger.debug(f"C-FIND processed in {time.time() - start:.3f}s")


# =========================================================================
#  Section 6: Pre-Store Tag Alignment (Fast-Path ReceivedInstanceCallback)
# =========================================================================

def _apply_tags_pydicom(ds, exam, inst_name):
    """Apply SIMRS-aligned DICOM tags to a pydicom Dataset in-place."""
    noorder = exam.get("noorder", "")
    kd = exam.get("kd_jenis_prw", "")
    acsn = build_acsn(noorder, kd)
    physician = dicom_sanitize(exam.get("nm_dokter", ""))
    proc_desc = dicom_sanitize(exam.get("nm_perawatan", ""))
    clinical = dicom_sanitize(exam.get("diagnosa_klinis", ""))
    modality = resolve_modality(kd)
    ae_title = get_ae_title(kd, modality, "ORTHANC")
    study_date = format_study_date(exam.get("tgl_periksa"))
    study_time = format_study_time(exam.get("jam"))

    ds.SpecificCharacterSet = "ISO_IR 192"
    ds.InstitutionName = dicom_sanitize(inst_name)
    ds.ReferringPhysicianName = physician
    ds.RequestingPhysician = physician
    ds.StudyDescription = proc_desc
    ds.RequestedProcedureDescription = proc_desc
    ds.ReasonForTheRequestedProcedure = clinical
    ds.RequestedProcedurePriority = "ROUTINE"

    if study_date:
        ds.StudyDate = study_date
    if study_time:
        ds.StudyTime = study_time

    if acsn:
        ds.AccessionNumber = acsn
        ds.RequestedProcedureID = acsn

    patient_name = dicom_sanitize(exam.get("nm_pasien", ""))
    if patient_name:
        ds.PatientName = patient_name
    patient_sex = map_sex(exam.get("jk", ""))
    if patient_sex:
        ds.PatientSex = patient_sex
    birth_date = format_birth_date(exam.get("tgl_lahir"))
    if birth_date:
        ds.PatientBirthDate = birth_date

    sps = pydicom.Dataset()
    sps.Modality = modality
    sps.ScheduledStationAETitle = ae_title
    sps.ScheduledProcedureStepStartDate = study_date
    sps.ScheduledProcedureStepStartTime = study_time
    sps.ScheduledPerformingPhysicianName = physician
    sps.ScheduledProcedureStepDescription = proc_desc
    sps.ScheduledStationName = "RADIOLOGI"
    sps.CommentsOnTheScheduledProcedureStep = clinical
    if acsn:
        sps.ScheduledProcedureStepID = acsn
    ds.ScheduledProcedureStepSequence = [sps]
    return acsn


def _dataset_to_bytes(ds):
    buf = BytesIO()
    ds.save_as(buf, write_like_original=True)
    return buf.getvalue()


def ReceivedInstanceCallback(receivedDicom, origin):
    """
    Pre-store callback for ALL incoming instances (DICOM_PROTOCOL and REST).
    1. Enforces hard disk backpressure (<5% or <2 GB free raises to abort store cleanly;
       never returns DISCARD so modalities do not falsely believe instances are stored).
    2. For DICOM_PROTOCOL, uses stop_before_pixels=True fast-path to skip pixel parsing
       if AccessionNumber is already valid, or aligns tags on unambiguous matches only.
    """
    is_critical, free_gb, free_pct = check_disk_pressure()
    if is_critical:
        raise RuntimeError(
            f"Orthanc storage disk critical ({free_gb:.2f} GB / {free_pct:.1f}% free) — rejecting ingestion"
        )

    if not HAS_PYDICOM or origin != orthanc.InstanceOrigin.DICOM_PROTOCOL:
        return orthanc.ReceivedInstanceAction.KEEP_AS_IS, receivedDicom

    try:
        ds_hdr = pydicom.dcmread(BytesIO(receivedDicom), stop_before_pixels=True)

        existing_acsn = str(getattr(ds_hdr, "AccessionNumber", "")).strip()
        if existing_acsn and existing_acsn not in ("-", "None", ""):
            return orthanc.ReceivedInstanceAction.KEEP_AS_IS, receivedDicom

        patient_id = str(getattr(ds_hdr, "PatientID", "")).strip()
        study_date_raw = str(getattr(ds_hdr, "StudyDate", "")).strip()
        modality = str(getattr(ds_hdr, "Modality", "")).strip().upper() or None
        if not patient_id or not study_date_raw:
            return orthanc.ReceivedInstanceAction.KEEP_AS_IS, receivedDicom

        if len(study_date_raw) == 8:
            study_date_sql = f"{study_date_raw[:4]}-{study_date_raw[4:6]}-{study_date_raw[6:]}"
        else:
            study_date_sql = study_date_raw

        exam, inst_name, status = find_simrs_exam_detailed(
            patient_id, study_date_sql, modality=modality
        )
        if status != "unique" or not exam:
            logger.debug(
                f"[AutoSync] Pre-store keep as-is for PID={patient_id}, "
                f"date={study_date_sql}, mod={modality}, match_status={status}"
            )
            return orthanc.ReceivedInstanceAction.KEEP_AS_IS, receivedDicom

        ds_full = pydicom.dcmread(BytesIO(receivedDicom))
        acsn = _apply_tags_pydicom(ds_full, exam, inst_name)
        modified_bytes = _dataset_to_bytes(ds_full)

        logger.info(
            f"[AutoSync] Pre-store aligned PID={patient_id}, mod={modality}, "
            f"ACSN={acsn}, no_rawat={exam['no_rawat']}"
        )
        return orthanc.ReceivedInstanceAction.MODIFY, modified_bytes

    except Exception as e:
        logger.error(f"[AutoSync] Pre-store exception: {e}", exc_info=True)
        return orthanc.ReceivedInstanceAction.KEEP_AS_IS, receivedDicom


# =========================================================================
#  Section 7: Priority SQLite WAL Preview Sync Queue & Bounded Workers
# =========================================================================

HIGH_PRIORITY_MODALITIES = {"CR", "DX", "US", "MG", "RF", "OT", "SC"}
RETRY_BACKOFF_SECS = (5, 15, 45, 120, 300)
MAX_RETRY_ATTEMPTS = 5
AWAITING_EXAM_INTERVAL_SECS = 30
AWAITING_EXAM_MAX_WAIT_SECS = 7200  # 2 hours


def is_from_webapps_converter(dicom, tags):
    """
    2-Layer filter identifying instances that originated from dicom-converter-api
    so we never bounce converted webapps images back to service.php.
    Layer 3 (generic Secondary Capture OFFIS/DCMTK) is intentionally removed
    so physical modalities emitting Secondary Capture still sync 1:1.
    """
    try:
        origin = dicom.GetInstanceOrigin()
        if origin != orthanc.InstanceOrigin.DICOM_PROTOCOL:
            return True

        calling_aet = ""
        if hasattr(dicom, "GetOriginCallingAet"):
            calling_aet = str(dicom.GetOriginCallingAet() or "").strip().upper()
        elif hasattr(dicom, "GetOriginAet"):
            calling_aet = str(dicom.GetOriginAet() or "").strip().upper()

        if calling_aet in ("SIMRS_CONVERTER", "CONVERTER", "DCMCONVERTER", "PYTHON_SCU", "PYNETDICOM"):
            return True
    except Exception:
        pass

    image_comments = str(tags.get("ImageComments", "")).strip().upper()
    conversion_type = str(tags.get("ConversionType", "")).strip().upper()
    sec_mfg = str(tags.get("SecondaryCaptureDeviceManufacturer", "")).strip().upper()

    if (
        "SOURCE_WEBAPPS" in image_comments
        or conversion_type == "WSD"
        or "SIMRS" in sec_mfg
        or "CONVERTER" in sec_mfg
    ):
        return True

    return False


def classify_service_php_response(http_status, body_text):
    """
    Classify response from SIMRS webapps service.php.
    service.php returns HTTP 201 for all errors and HTTP 200 (metadata.code == 200) on success.
    Returns (outcome: 'done' | 'auth_error' | 'retryable' | 'permanent', detail: str).
    """
    detail = (body_text or "")[:300]
    try:
        payload = json.loads(body_text)
        meta = payload.get("metadata") or {}
        code = int(meta.get("code", http_status))
        msg = str(meta.get("message", "")).strip()
        detail = f"code={code} msg={msg}"
        msg_lower = msg.lower()

        if code == 200:
            return "done", detail
        if "sudah ada" in msg_lower:
            return "done", detail
        if "username" in msg_lower or "password" in msg_lower:
            return "auth_error", detail
        if any(tok in msg_lower for tok in ("tidak valid", "tidak boleh kosong", "format tanggal", "bukan gambar")):
            return "permanent", detail
        return "retryable", detail
    except Exception:
        if 200 <= http_status < 300:
            return "done", detail
        if http_status in (401, 403):
            return "auth_error", detail
        if 400 <= http_status < 500:
            return "permanent", detail
        return "retryable", detail


class PreviewSyncQueue:
    """Thread-safe persistent SQLite WAL priority queue for 1:1 SIMRS preview uploads."""

    def __init__(self, db_path=None):
        self.db_path = db_path or _env("ORTHANC_QUEUE_DB", "/var/lib/orthanc/queue/preview_sync.db")
        parent = os.path.dirname(self.db_path)
        if parent:
            os.makedirs(parent, exist_ok=True)
        self._lock = threading.Lock()
        self._wake = threading.Condition()
        self._stop = threading.Event()
        self._workers = []
        self._init_db()

    def _connect(self):
        conn = sqlite3.connect(self.db_path, timeout=10.0, check_same_thread=False)
        conn.row_factory = sqlite3.Row
        conn.execute("PRAGMA journal_mode=WAL")
        conn.execute("PRAGMA synchronous=NORMAL")
        conn.execute("PRAGMA busy_timeout=5000")
        return conn

    def _init_db(self):
        with self._lock:
            conn = self._connect()
            try:
                conn.execute("""
                    CREATE TABLE IF NOT EXISTS preview_queue (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        instance_id TEXT NOT NULL UNIQUE,
                        patient_id TEXT NOT NULL,
                        study_date TEXT NOT NULL,
                        modality TEXT NOT NULL DEFAULT '',
                        acsn TEXT NOT NULL DEFAULT '',
                        sop_uid TEXT NOT NULL DEFAULT '',
                        priority INTEGER NOT NULL DEFAULT 2,
                        status TEXT NOT NULL DEFAULT 'pending',
                        attempts INTEGER NOT NULL DEFAULT 0,
                        next_retry_at REAL NOT NULL,
                        last_error TEXT NOT NULL DEFAULT '',
                        created_at REAL NOT NULL,
                        updated_at REAL NOT NULL
                    )
                """)
                conn.execute("""
                    CREATE INDEX IF NOT EXISTS idx_preview_queue_pick
                    ON preview_queue (status, priority, next_retry_at, id)
                """)
                conn.commit()
            finally:
                conn.close()

    def recover_interrupted(self):
        """Reset rows left in 'processing' across container restarts back to 'pending'."""
        now = time.time()
        with self._lock:
            conn = self._connect()
            try:
                cur = conn.execute(
                    "UPDATE preview_queue SET status='pending', next_retry_at=?, updated_at=? "
                    "WHERE status='processing'",
                    (now, now),
                )
                conn.commit()
                if cur.rowcount:
                    logger.info(f"[PreviewQueue] Recovered {cur.rowcount} interrupted job(s) -> pending")
            finally:
                conn.close()

    def enqueue(self, instance_id, patient_id, study_date, modality="", acsn="", sop_uid=""):
        now = time.time()
        mod_up = (modality or "").strip().upper()
        priority = 1 if mod_up in HIGH_PRIORITY_MODALITIES else 2
        with self._lock:
            conn = self._connect()
            try:
                conn.execute("""
                    INSERT INTO preview_queue (
                        instance_id, patient_id, study_date, modality, acsn, sop_uid,
                        priority, status, attempts, next_retry_at, created_at, updated_at
                    ) VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', 0, ?, ?, ?)
                    ON CONFLICT(instance_id) DO UPDATE SET
                        acsn = CASE WHEN excluded.acsn != '' THEN excluded.acsn ELSE preview_queue.acsn END,
                        status = CASE
                            WHEN preview_queue.status IN ('awaiting_exam', 'dead_letter') THEN 'pending'
                            ELSE preview_queue.status
                        END,
                        next_retry_at = CASE
                            WHEN preview_queue.status IN ('awaiting_exam', 'dead_letter') THEN excluded.next_retry_at
                            ELSE preview_queue.next_retry_at
                        END,
                        updated_at = excluded.updated_at
                """, (
                    instance_id, patient_id, study_date, mod_up, acsn, sop_uid,
                    priority, now, now, now,
                ))
                conn.commit()
            finally:
                conn.close()
        with self._wake:
            self._wake.notify()

    def claim_next(self):
        """Claim the highest-priority ready row atomically."""
        now = time.time()
        with self._lock:
            conn = self._connect()
            try:
                row = conn.execute("""
                    SELECT * FROM preview_queue
                    WHERE status IN ('pending', 'awaiting_exam', 'auth_paused')
                      AND next_retry_at <= ?
                    ORDER BY priority ASC, next_retry_at ASC, id ASC
                    LIMIT 1
                """, (now,)).fetchone()
                if not row:
                    return None
                cur = conn.execute(
                    "UPDATE preview_queue SET status='processing', updated_at=? "
                    "WHERE id=? AND status=?",
                    (now, row["id"], row["status"]),
                )
                conn.commit()
                if cur.rowcount == 0:
                    return None
                return dict(row)
            finally:
                conn.close()

    def mark_done(self, row_id):
        now = time.time()
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "UPDATE preview_queue SET status='done', last_error='', updated_at=? WHERE id=?",
                    (now, row_id),
                )
                conn.commit()
            finally:
                conn.close()

    def mark_awaiting_exam(self, row, reason):
        now = time.time()
        age = now - float(row["created_at"])
        if age >= AWAITING_EXAM_MAX_WAIT_SECS:
            self.mark_dead_letter(row["id"], f"Exam not found after 2h: {reason}")
            return
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "UPDATE preview_queue SET status='awaiting_exam', next_retry_at=?, last_error=?, updated_at=? WHERE id=?",
                    (now + AWAITING_EXAM_INTERVAL_SECS, reason[:300], now, row["id"]),
                )
                conn.commit()
            finally:
                conn.close()

    def mark_auth_paused(self, row_id, reason):
        now = time.time()
        logger.critical(f"[PreviewQueue] Credential/Auth failure on row {row_id}: {reason}")
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "UPDATE preview_queue SET status='auth_paused', next_retry_at=?, last_error=?, updated_at=? WHERE id=?",
                    (now + 60.0, reason[:300], now, row_id),
                )
                conn.commit()
            finally:
                conn.close()

    def mark_retry_or_dead_letter(self, row, error_msg):
        attempts = int(row["attempts"]) + 1
        if attempts >= MAX_RETRY_ATTEMPTS:
            self.mark_dead_letter(row["id"], error_msg)
            return
        base_delay = RETRY_BACKOFF_SECS[min(attempts - 1, len(RETRY_BACKOFF_SECS) - 1)]
        jitter = random.uniform(0.0, base_delay * 0.25)
        next_at = time.time() + base_delay + jitter
        now = time.time()
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "UPDATE preview_queue SET status='pending', attempts=?, next_retry_at=?, last_error=?, updated_at=? WHERE id=?",
                    (attempts, next_at, error_msg[:300], now, row["id"]),
                )
                conn.commit()
            finally:
                conn.close()

    def mark_dead_letter(self, row_id, error_msg):
        now = time.time()
        logger.error(f"[PreviewQueue] Row {row_id} moved to dead_letter: {error_msg}")
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "UPDATE preview_queue SET status='dead_letter', last_error=?, updated_at=? WHERE id=?",
                    (error_msg[:300], now, row_id),
                )
                conn.commit()
            finally:
                conn.close()

    def cleanup_old(self, done_days=7, dead_days=30):
        now = time.time()
        with self._lock:
            conn = self._connect()
            try:
                conn.execute(
                    "DELETE FROM preview_queue WHERE status='done' AND updated_at < ?",
                    (now - done_days * 86400,),
                )
                conn.execute(
                    "DELETE FROM preview_queue WHERE status='dead_letter' AND updated_at < ?",
                    (now - dead_days * 86400,),
                )
                conn.commit()
            finally:
                conn.close()

    def start_workers(self, count=3):
        self.recover_interrupted()
        self._stop.clear()
        for idx in range(count):
            t = threading.Thread(target=self._worker_loop, args=(idx,), daemon=True, name=f"preview-worker-{idx}")
            t.start()
            self._workers.append(t)
        cleaner = threading.Thread(target=self._cleanup_loop, daemon=True, name="preview-cleaner")
        cleaner.start()
        self._workers.append(cleaner)
        logger.info(f"[PreviewQueue] Started {count} bounded preview sync workers (DB: {self.db_path})")

    def _cleanup_loop(self):
        while not self._stop.wait(3600):
            try:
                self.cleanup_old()
            except Exception as e:
                logger.warning(f"[PreviewQueue] Cleanup error: {e}")

    def _worker_loop(self, worker_idx):
        while not self._stop.is_set():
            row = None
            try:
                row = self.claim_next()
                if row is None:
                    with self._wake:
                        self._wake.wait(timeout=2.0)
                    continue
                self._process_row(row)
            except Exception as e:
                logger.error(f"[PreviewQueue-{worker_idx}] Unexpected worker error: {e}", exc_info=True)
                if row is not None:
                    self.mark_retry_or_dead_letter(row, str(e))

    def _process_row(self, row):
        if not is_preview_upload_enabled():
            logger.debug(f"[PreviewQueue] Preview upload disabled; skipping row {row['id']}")
            self.mark_done(row["id"])
            return

        instance_id = row["instance_id"]
        patient_id = row["patient_id"]
        study_date = row["study_date"]
        modality = row["modality"] or None
        acsn = row["acsn"] or None
        sop_uid = row["sop_uid"] or instance_id[:12]

        if len(study_date) == 8:
            study_date_sql = f"{study_date[:4]}-{study_date[4:6]}-{study_date[6:]}"
        else:
            study_date_sql = study_date

        # Require completed periksa_radiologi for gambar_radiologi FK semantics
        exam, _, match_status = find_simrs_exam_detailed(
            patient_id, study_date_sql, modality=modality, acsn=acsn, require_performed=True
        )
        if match_status == "none" or not exam:
            self.mark_awaiting_exam(row, f"No periksa_radiologi yet for PID={patient_id} date={study_date_sql}")
            return
        if match_status == "ambiguous":
            self.mark_dead_letter(row["id"], f"Ambiguous same-day exam for PID={patient_id} mod={modality}")
            return

        # Fetch rendered lossless PNG preview from Orthanc loopback
        try:
            _, img_bytes = call_orthanc_http(f"/instances/{instance_id}/rendered", method="GET")
        except urllib.error.HTTPError as e:
            if e.code in (401, 403):
                self.mark_auth_paused(row["id"], f"Orthanc HTTP {e.code} on /rendered")
                return
            if e.code == 404:
                self.mark_dead_letter(row["id"], f"Orthanc instance {instance_id} not found (404)")
                return
            self.mark_retry_or_dead_letter(row, f"Orthanc HTTP {e.code}")
            return
        except Exception as e:
            self.mark_retry_or_dead_letter(row, f"Orthanc render error: {e}")
            return

        if not img_bytes:
            self.mark_retry_or_dead_letter(row, "Empty rendered preview bytes")
            return

        magic = img_bytes[:4].hex()
        ext = ".jpg" if magic[:6] == "ffd8ff" else ".png"

        no_rawat = exam["no_rawat"]
        tgl = str(exam["tgl_periksa"])
        jam = str(exam["jam"])
        filename = f"CR_{sop_uid.replace('.', '_')}{ext}"
        rel_path = f"pages/upload/{filename}"

        # Idempotent pre-check in SIMRS gambar_radiologi
        try:
            conn = get_db_pool().connection()
            try:
                with conn.cursor() as cur:
                    cur.execute(
                        "SELECT COUNT(*) AS cnt FROM gambar_radiologi "
                        "WHERE no_rawat = %s AND tgl_periksa = %s AND jam = %s "
                        "AND (lokasi_gambar = %s OR lokasi_gambar LIKE %s)",
                        (no_rawat, tgl, jam, rel_path, f"%{filename}%"),
                    )
                    chk = cur.fetchone()
                    if chk and chk.get("cnt", 0) > 0:
                        self.mark_done(row["id"])
                        return
            finally:
                conn.close()
        except Exception as chk_err:
            logger.debug(f"[PreviewQueue] Pre-check error (continuing upload): {chk_err}")

        webapps_url = _env("SIMRS_WEBAPPS_URL")
        web_user = _env("SIMRS_WEBAPPS_USER")
        web_pass = _env("SIMRS_WEBAPPS_PASS")
        b64_img = base64.b64encode(img_bytes).decode()

        payload = json.dumps({
            "norawat": no_rawat,
            "tanggal": tgl,
            "jam": jam,
            "namafile": filename,
            "file": b64_img,
        }).encode()

        req = urllib.request.Request(
            webapps_url,
            data=payload,
            headers={
                "Content-Type": "application/json",
                "Username": web_user,
                "Password": web_pass,
            },
            method="POST",
        )
        try:
            with urllib.request.urlopen(req, timeout=15) as resp:
                resp_body = resp.read().decode("utf-8", errors="replace")
                outcome, detail = classify_service_php_response(resp.status, resp_body)
        except urllib.error.HTTPError as e:
            err_body = e.read().decode("utf-8", errors="replace") if e.fp else ""
            outcome, detail = classify_service_php_response(e.code, err_body)
        except Exception as e:
            self.mark_retry_or_dead_letter(row, f"Webapps network error: {e}")
            return

        if outcome == "done":
            logger.info(f"[PreviewQueue] Uploaded {filename} for no_rawat={no_rawat} ({detail})")
            self.mark_done(row["id"])
        elif outcome == "auth_error":
            self.mark_auth_paused(row["id"], f"service.php auth rejected: {detail}")
        elif outcome == "permanent":
            self.mark_dead_letter(row["id"], f"service.php permanent error: {detail}")
        else:
            self.mark_retry_or_dead_letter(row, f"service.php retryable error: {detail}")


PREVIEW_QUEUE = None


def get_preview_queue():
    global PREVIEW_QUEUE
    if PREVIEW_QUEUE is None:
        PREVIEW_QUEUE = PreviewSyncQueue()
    return PREVIEW_QUEUE


def OnStoredInstance(dicom, instanceId):
    """
    Post-store callback (<2 ms): checks 2-layer anti-loop filter and enqueues
    the instance into the persistent priority SQLite WAL queue.
    """
    try:
        if not is_preview_upload_enabled():
            logger.debug(f"[AutoSync] Preview upload disabled; skipping {instanceId}")
            return

        tags = {}
        try:
            tags = json.loads(dicom.GetInstanceSimplifiedJson())
        except Exception:
            pass

        patient_id = str(tags.get("PatientID", "")).strip()
        study_date_raw = str(tags.get("StudyDate", "")).strip()
        acsn = str(tags.get("AccessionNumber", "")).strip()
        modality = str(tags.get("Modality", "")).strip().upper()
        sop_uid = str(tags.get("SOPInstanceUID", "")).strip()

        if not patient_id or not study_date_raw:
            return

        if is_from_webapps_converter(dicom, tags):
            logger.debug(f"[AutoSync] Skipping webapps-originated instance {instanceId}")
            return

        get_preview_queue().enqueue(
            instance_id=instanceId,
            patient_id=patient_id,
            study_date=study_date_raw,
            modality=modality,
            acsn=acsn,
            sop_uid=sop_uid,
        )
    except Exception as e:
        logger.error(f"[AutoSync] OnStoredInstance exception: {e}", exc_info=True)


def OnEnqueueStudyRest(output, uri, **request):
    """
    REST hook POST /simrs-sync/enqueue-study {"study_id": "..."}
    Enqueues all instances of a reconciled physical study into PreviewSyncQueue
    after /studies/{id}/modify (since /modify instances bypass DICOM_PROTOCOL origin).
    """
    if request.get("method") != "POST":
        output.SendMethodNotAllowed("POST")
        return
    if not is_preview_upload_enabled():
        output.AnswerBuffer(json.dumps({"status": "disabled", "enqueued": 0}), "application/json")
        return
    try:
        body = json.loads(request.get("body", "{}") or "{}")
        study_id = str(body.get("study_id", "")).strip()
        if not study_id:
            output.AnswerBuffer(json.dumps({"error": "study_id required"}), "application/json")
            return
        _, raw_study = call_orthanc_http(f"/studies/{study_id}", method="GET")
        study_info = json.loads(raw_study)
        enqueued = 0
        for series_id in study_info.get("Series", []):
            _, raw_series = call_orthanc_http(f"/series/{series_id}", method="GET")
            series_info = json.loads(raw_series)
            series_tags = series_info.get("MainDicomTags", {})
            modality = str(series_tags.get("Modality", "")).strip().upper()
            for inst_id in series_info.get("Instances", []):
                _, raw_tags = call_orthanc_http(f"/instances/{inst_id}/simplified-tags", method="GET")
                tags = json.loads(raw_tags)
                image_comments = str(tags.get("ImageComments", "")).upper()
                sec_mfg = str(tags.get("SecondaryCaptureDeviceManufacturer", "")).upper()
                if "SOURCE_WEBAPPS" in image_comments or "SIMRS" in sec_mfg or "CONVERTER" in sec_mfg:
                    continue
                pid = str(tags.get("PatientID", "")).strip()
                sdate = str(tags.get("StudyDate", "")).strip()
                if pid and sdate:
                    get_preview_queue().enqueue(
                        instance_id=inst_id,
                        patient_id=pid,
                        study_date=sdate,
                        modality=modality or str(tags.get("Modality", "")).strip().upper(),
                        acsn=str(tags.get("AccessionNumber", "")).strip(),
                        sop_uid=str(tags.get("SOPInstanceUID", "")).strip(),
                    )
                    enqueued += 1
        output.AnswerBuffer(json.dumps({"status": "ok", "enqueued": enqueued}), "application/json")
    except Exception as e:
        logger.error(f"[RestEnqueue] Error: {e}", exc_info=True)
        output.AnswerBuffer(json.dumps({"status": "error", "error": str(e)}), "application/json")


# =========================================================================
#  Section 8: Plugin Registration
# =========================================================================

def register_plugin():
    validate_required_env()
    get_preview_queue().start_workers(count=3)
    orthanc.RegisterWorklistCallback(OnWorklist)
    if HAS_PYDICOM:
        orthanc.RegisterReceivedInstanceCallback(ReceivedInstanceCallback)
        logger.info("Fast-path ReceivedInstanceCallback registered.")
    else:
        logger.warning("pydicom not installed -- pre-store tag alignment disabled.")
    orthanc.RegisterOnStoredInstanceCallback(OnStoredInstance)
    if hasattr(orthanc, "RegisterRestCallback"):
        orthanc.RegisterRestCallback("/simrs-sync/enqueue-study", OnEnqueueStudyRest)
    logger.info("Orthanc SIMRS plugin initialized (C-FIND + Fast-Path Pre-Store + Priority SQLite Sync).")


if _env("ORTHANC_PLUGIN_AUTO_REGISTER", "1") == "1" and hasattr(orthanc, "RegisterWorklistCallback"):
    register_plugin()
