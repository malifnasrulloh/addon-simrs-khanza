-- SATUSEHAT Playbook Per-Resource MySQL Persistence & Alkes Mapping Tables
-- Database: siknu (192.168.59.105)
-- Date: 2026-12-16

CREATE TABLE IF NOT EXISTS satu_sehat_mapping_alkes (
  kode_brng VARCHAR(15) NOT NULL,
  alkes_code VARCHAR(20) NOT NULL,
  alkes_system VARCHAR(100) NOT NULL DEFAULT 'http://sys-ids.kemkes.go.id/kfa',
  alkes_display VARCHAR(150) NOT NULL,
  kfa_type VARCHAR(30) DEFAULT NULL,
  unit_code VARCHAR(15) DEFAULT NULL,
  unit_system VARCHAR(80) DEFAULT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (kode_brng),
  INDEX idx_alkes_code (alkes_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_consent (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_device (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_deviceusestatement (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_medicationadministration (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_medicationstatement_playbook (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_observation_playbook (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_riskassessment (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_goal (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_procedure_playbook (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_servicerequest_playbook (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_composition_playbook (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS satu_sehat_relatedperson (
  module_key VARCHAR(40) NOT NULL,
  local_key VARCHAR(120) NOT NULL,
  no_rawat VARCHAR(25) NOT NULL DEFAULT '',
  satusehat_id VARCHAR(64) NOT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (module_key, local_key),
  INDEX idx_no_rawat (no_rawat)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
