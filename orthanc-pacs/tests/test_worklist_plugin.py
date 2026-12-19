"""
Unit tests for orthanc-pacs/orthanc-config/worklist_plugin.py
Mocks `orthanc`, `pymysql`, and `dbutils` so tests run cleanly offline.
"""

import json
import os
import sys
import tempfile
import types
import unittest
from unittest.mock import MagicMock, patch

# Provide lightweight stub modules before importing worklist_plugin
orthanc_stub = types.ModuleType("orthanc")
orthanc_stub.InstanceOrigin = types.SimpleNamespace(
    DICOM_PROTOCOL="DICOM_PROTOCOL",
    REST_API="REST_API",
)
orthanc_stub.ReceivedInstanceAction = types.SimpleNamespace(
    KEEP_AS_IS="KEEP_AS_IS",
    MODIFY="MODIFY",
    DISCARD="DISCARD",
)
orthanc_stub.RegisterWorklistCallback = MagicMock()
orthanc_stub.RegisterReceivedInstanceCallback = MagicMock()
orthanc_stub.RegisterOnStoredInstanceCallback = MagicMock()
orthanc_stub.RegisterRestCallback = MagicMock()
sys.modules.setdefault("orthanc", orthanc_stub)

if "pymysql" not in sys.modules:
    pymysql_stub = types.ModuleType("pymysql")
    pymysql_stub.cursors = types.SimpleNamespace(DictCursor=object)
    sys.modules["pymysql"] = pymysql_stub

if "dbutils" not in sys.modules:
    dbutils_stub = types.ModuleType("dbutils")
    pooled_stub = types.ModuleType("dbutils.pooled_db")
    pooled_stub.PooledDB = MagicMock()
    dbutils_stub.pooled_db = pooled_stub
    sys.modules["dbutils"] = dbutils_stub
    sys.modules["dbutils.pooled_db"] = pooled_stub

os.environ["ORTHANC_SKIP_ENV_CHECK"] = "1"
os.environ["ORTHANC_PLUGIN_AUTO_REGISTER"] = "0"

PLUGIN_DIR = os.path.abspath(
    os.path.join(os.path.dirname(__file__), "..", "orthanc-config")
)
if PLUGIN_DIR not in sys.path:
    sys.path.insert(0, PLUGIN_DIR)

import worklist_plugin as wp  # noqa: E402


class TestWorklistPluginHardening(unittest.TestCase):
    def setUp(self):
        wp._exam_cache._data.clear()
        wp._setting_cache._data.clear()
        wp._modality_map_cache._data.clear()

    def test_validate_required_env_fails_fast(self):
        with patch.dict(os.environ, {"ORTHANC_SKIP_ENV_CHECK": "0", "DB_HOST": ""}, clear=True):
            with self.assertRaises(RuntimeError) as ctx:
                wp.validate_required_env()
            self.assertIn("Missing required environment variable", str(ctx.exception))

    def test_classify_service_php_response(self):
        self.assertEqual(
            wp.classify_service_php_response(
                200, json.dumps({"metadata": {"code": 200, "message": "File berhasil diupload"}})
            )[0],
            "done",
        )
        self.assertEqual(
            wp.classify_service_php_response(
                201, json.dumps({"metadata": {"code": 201, "message": "Data gambar sudah ada"}})
            )[0],
            "done",
        )
        self.assertEqual(
            wp.classify_service_php_response(
                201, json.dumps({"metadata": {"code": 201, "message": "Username & Password salah..!!"}})
            )[0],
            "auth_error",
        )
        self.assertEqual(
            wp.classify_service_php_response(
                201, json.dumps({"metadata": {"code": 201, "message": "File bukan gambar yang valid (harus JPG atau PNG)"}})
            )[0],
            "permanent",
        )
        self.assertEqual(
            wp.classify_service_php_response(
                201, json.dumps({"metadata": {"code": 201, "message": "Gagal menyimpan file"}})
            )[0],
            "retryable",
        )

    def test_is_from_webapps_converter_allows_physical_secondary_capture(self):
        dicom_mock = MagicMock()
        dicom_mock.GetInstanceOrigin.return_value = orthanc_stub.InstanceOrigin.DICOM_PROTOCOL
        dicom_mock.GetOriginCallingAet.return_value = "USG_MINDRAY"

        # Secondary Capture from physical modality with blank or OFFIS Manufacturer must NOT be skipped
        tags = {
            "SOPClassUID": "1.2.840.10008.5.1.4.1.1.7",
            "Manufacturer": "",
            "ImageComments": "",
        }
        self.assertFalse(wp.is_from_webapps_converter(dicom_mock, tags))

        # Explicit SOURCE_WEBAPPS marker MUST be skipped
        tags_web = {
            "SOPClassUID": "1.2.840.10008.5.1.4.1.1.7",
            "ImageComments": "SOURCE_WEBAPPS",
            "ConversionType": "WSD",
        }
        self.assertTrue(wp.is_from_webapps_converter(dicom_mock, tags_web))

        # Non-DICOM origin (REST / /modify) MUST be skipped by OnStoredInstance
        dicom_rest = MagicMock()
        dicom_rest.GetInstanceOrigin.return_value = orthanc_stub.InstanceOrigin.REST_API
        self.assertTrue(wp.is_from_webapps_converter(dicom_rest, tags))

    def test_preview_queue_priority_and_crash_recovery(self):
        with tempfile.TemporaryDirectory() as tmp:
            db_file = os.path.join(tmp, "preview_sync.db")
            q = wp.PreviewSyncQueue(db_path=db_file)

            # Enqueue CT first (priority 2), then CR (priority 1)
            q.enqueue("inst-ct-1", "001", "20261217", modality="CT", sop_uid="1.2.3.1")
            q.enqueue("inst-cr-1", "002", "20261217", modality="CR", sop_uid="1.2.3.2")

            first = q.claim_next()
            self.assertIsNotNone(first)
            self.assertEqual(first["instance_id"], "inst-cr-1")
            self.assertEqual(first["priority"], 1)

            # Simulate crash while 'inst-cr-1' is 'processing' -> recover_interrupted resets to pending
            q.recover_interrupted()
            recovered = q.claim_next()
            self.assertEqual(recovered["instance_id"], "inst-cr-1")

            # Mark CR done, next should be CT
            q.mark_done(recovered["id"])
            second = q.claim_next()
            self.assertEqual(second["instance_id"], "inst-ct-1")
            self.assertEqual(second["priority"], 2)

            # Simulate 5 failures -> dead_letter
            for i in range(wp.MAX_RETRY_ATTEMPTS):
                q.mark_retry_or_dead_letter(second, f"err {i}")
                if i < wp.MAX_RETRY_ATTEMPTS - 1:
                    # Force next_retry_at to past for test
                    with q._lock:
                        c = q._connect()
                        c.execute("UPDATE preview_queue SET next_retry_at=0 WHERE id=?", (second["id"],))
                        c.commit()
                        c.close()
                    second = q.claim_next()

            with q._lock:
                c = q._connect()
                st = c.execute("SELECT status FROM preview_queue WHERE id=?", (second["id"],)).fetchone()["status"]
                c.close()
            self.assertEqual(st, "dead_letter")

    def test_filter_exam_candidates_modality_disambiguation(self):
        wp._modality_map_cache.set("map", {"RAD01": "CR", "RAD02": "US"}, 600)
        rows = [
            {"noorder": "PR001", "kd_jenis_prw": "RAD01", "no_rawat": "R1"},
            {"noorder": "PR002", "kd_jenis_prw": "RAD02", "no_rawat": "R1"},
        ]
        sel_us, st_us = wp._filter_exam_candidates(rows, modality="US")
        self.assertEqual(st_us, "unique")
        self.assertEqual(sel_us["noorder"], "PR002")

        sel_cr, st_cr = wp._filter_exam_candidates(rows, modality="CR")
        self.assertEqual(st_cr, "unique")
        self.assertEqual(sel_cr["noorder"], "PR001")

        # Ambiguous when modality is None and 2 rows exist
        sel_amb, st_amb = wp._filter_exam_candidates(rows, modality=None)
        self.assertIsNone(sel_amb)
        self.assertEqual(st_amb, "ambiguous")

    def test_disk_backpressure_blocks_received_instance(self):
        with patch.object(wp, "check_disk_pressure", return_value=(True, 1.2, 1.9)):
            with self.assertRaises(RuntimeError):
                wp.ReceivedInstanceCallback(b"fake-dicom", orthanc_stub.InstanceOrigin.DICOM_PROTOCOL)

    def test_parse_worklist_query_handles_dicom_bytes_and_json(self):
        from io import BytesIO
        import pydicom
        from pydicom.dataset import Dataset, FileMetaDataset
        from pydicom.uid import ExplicitVRLittleEndian

        fm = FileMetaDataset()
        fm.TransferSyntaxUID = ExplicitVRLittleEndian
        fm.MediaStorageSOPClassUID = "1.2.840.10008.5.1.4.31"
        fm.MediaStorageSOPInstanceUID = "1.2.3.4"
        ds = Dataset()
        ds.file_meta = fm
        ds.PatientID = "RM12345"
        ds.AccessionNumber = "ACSN99"
        sps = Dataset()
        sps.Modality = "CT"
        ds.ScheduledProcedureStepSequence = [sps]
        buf = BytesIO()
        ds.save_as(buf, write_like_original=False)

        q_bytes = MagicMock()
        q_bytes.WorklistGetDicomQuery.return_value = buf.getvalue()
        parsed = wp._parse_worklist_query(q_bytes)
        self.assertEqual(parsed["PatientID"], "RM12345")
        self.assertEqual(parsed["AccessionNumber"], "ACSN99")
        self.assertEqual(parsed["ScheduledProcedureStepSequence"][0]["Modality"], "CT")

        q_json = MagicMock()
        q_json.WorklistGetDicomQuery.return_value = '{"PatientID":"RM777"}'
        self.assertEqual(wp._parse_worklist_query(q_json)["PatientID"], "RM777")

    def test_preview_upload_disabled_flag(self):
        with patch.dict(os.environ, {
            "ORTHANC_SKIP_ENV_CHECK": "0",
            "SIMRS_PREVIEW_UPLOAD_ENABLED": "false",
            "DB_HOST": "db",
            "DB_USER": "u",
            "DB_PASS": "p",
            "DB_NAME": "sik",
            "ORTHANC_WEB_USER": "o",
            "ORTHANC_WEB_PASS": "op",
        }, clear=True):
            self.assertFalse(wp.is_preview_upload_enabled())
            # Must pass without SIMRS_WEBAPPS_* when preview upload is disabled
            wp.validate_required_env()


if __name__ == "__main__":
    unittest.main()
