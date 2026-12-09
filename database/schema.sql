-- Мини-приложение общежития: схема базы данных.
-- Импорт через phpMyAdmin в пустую базу (без CREATE DATABASE).
SET NAMES utf8mb4;

-- ============================================================
-- Пользователи Telegram
-- ============================================================
CREATE TABLE users (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tg_id BIGINT UNSIGNED NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  first_name VARCHAR(100) NOT NULL,
  is_admin TINYINT(1) NOT NULL DEFAULT 0,
  archived_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_users_tg_id (tg_id),
  KEY idx_users_archived (archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Должности (статусы)
-- ============================================================
CREATE TABLE positions (
  code VARCHAR(32) NOT NULL,
  name VARCHAR(100) NOT NULL,
  needs_floor TINYINT(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_positions (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  position_code VARCHAR(32) NOT NULL,
  floor TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_positions (user_id, position_code, floor),
  KEY idx_user_positions_code (position_code),
  CONSTRAINT fk_user_positions_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_user_positions_position
    FOREIGN KEY (position_code) REFERENCES positions (code) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Дополнительные права на этажи
-- ============================================================
CREATE TABLE user_floor_access (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NOT NULL,
  floor TINYINT UNSIGNED NOT NULL,
  granted_by INT UNSIGNED NULL DEFAULT NULL,
  granted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_user_floor_access (user_id, floor),
  KEY idx_user_floor_access_floor (floor),
  CONSTRAINT fk_user_floor_access_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
  CONSTRAINT fk_user_floor_access_granted_by
    FOREIGN KEY (granted_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Жильцы (id постоянный, переживает переселения)
-- ============================================================
CREATE TABLE residents (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  room SMALLINT UNSIGNED NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  first_name VARCHAR(100) NOT NULL,
  patronymic VARCHAR(100) NULL DEFAULT NULL,
  archived_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_residents_room (room),
  KEY idx_residents_name (last_name, first_name),
  KEY idx_residents_archived (archived_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Проживания (заселение на этаж).
-- Переноса «N / белых отрезков» нет: при переезде на другой этаж
-- старое проживание закрывается, новое начинается с чистой строки.
-- ============================================================
CREATE TABLE stays (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  resident_id INT UNSIGNED NOT NULL,
  floor TINYINT UNSIGNED NOT NULL,
  started_on DATE NOT NULL,
  ended_at DATETIME NULL DEFAULT NULL,
  moved_by INT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_stays_resident (resident_id),
  KEY idx_stays_floor (floor),
  active_stay TINYINT GENERATED ALWAYS AS (IF(ended_at IS NULL, 1, NULL)) VIRTUAL,
  UNIQUE KEY uq_stays_active (resident_id, active_stay),
  CONSTRAINT fk_stays_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE,
  CONSTRAINT fk_stays_moved_by
    FOREIGN KEY (moved_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Даты этажа (дежурства / четырёхчасовые)
-- ============================================================
CREATE TABLE duty_dates (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  floor TINYINT UNSIGNED NOT NULL,
  duty_date DATE NOT NULL,
  is_mandatory TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  cancelled_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_duty_dates_floor (floor, duty_date),
  KEY idx_duty_dates_created_by (created_by),
  -- Уникальность активной даты на этаже на уровне базы.
  -- Отменённую дату можно добавить заново: у неё active_date = NULL.
  active_date DATE GENERATED ALWAYS AS (IF(cancelled_at IS NULL, duty_date, NULL)) VIRTUAL,
  UNIQUE KEY uq_duty_dates_active (floor, active_date),
  CONSTRAINT fk_duty_dates_created_by
    FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Списания (пополнение баланса половинок)
-- ============================================================
CREATE TABLE debits (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  resident_id INT UNSIGNED NOT NULL,
  amount INT UNSIGNED NOT NULL,
  comment TEXT NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_debits_resident (resident_id),
  KEY idx_debits_created_by (created_by),
  CONSTRAINT fk_debits_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE,
  CONSTRAINT fk_debits_created_by
    FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Половинки: одна строка = одна половинка, привязка к жильцу.
-- Свободна:  spent_attendance_id IS NULL AND removed_at IS NULL
-- Потрачена: ссылка на attendance (оранжевый квадрат на дату)
-- Снята:     removed_at + ссылка на запись штрафа
-- ============================================================
CREATE TABLE debit_units (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  debit_id INT UNSIGNED NOT NULL,
  resident_id INT UNSIGNED NOT NULL,
  spent_attendance_id INT UNSIGNED NULL DEFAULT NULL,
  spent_by INT UNSIGNED NULL DEFAULT NULL,
  spent_at DATETIME NULL DEFAULT NULL,
  removed_at DATETIME NULL DEFAULT NULL,
  removed_by INT UNSIGNED NULL DEFAULT NULL,
  fine_id INT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_debit_units_resident (resident_id),
  KEY idx_debit_units_debit (debit_id),
  KEY idx_debit_units_spent_by (spent_by),
  KEY idx_debit_units_removed_by (removed_by),
  CONSTRAINT fk_debit_units_debit
    FOREIGN KEY (debit_id) REFERENCES debits (id) ON DELETE CASCADE,
  CONSTRAINT fk_debit_units_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE,
  CONSTRAINT fk_debit_units_spent_by
    FOREIGN KEY (spent_by) REFERENCES users (id) ON DELETE SET NULL,
  CONSTRAINT fk_debit_units_removed_by
    FOREIGN KEY (removed_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Штрафы: забирают одну половинку с баланса (не с квадратов)
-- ============================================================
CREATE TABLE fines (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  resident_id INT UNSIGNED NOT NULL,
  unit_id INT UNSIGNED NOT NULL,
  comment TEXT NOT NULL,
  created_by INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_fines_resident (resident_id),
  KEY idx_fines_unit (unit_id),
  KEY idx_fines_created_by (created_by),
  CONSTRAINT fk_fines_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE,
  CONSTRAINT fk_fines_unit
    FOREIGN KEY (unit_id) REFERENCES debit_units (id),
  CONSTRAINT fk_fines_created_by
    FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Отметки и оранжевые квадраты.
-- kind='present' — фиолетовая отметка «засчитать по ФИО».
-- kind='debit'   — оранжевый квадрат, потрачена половинка (debit_unit_id).
-- На пару (проживание, дата) максимум одна запись: квадрат не бывает
-- одновременно фиолетовым и оранжевым.
-- ============================================================
CREATE TABLE attendance (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  stay_id INT UNSIGNED NOT NULL,
  duty_date_id INT UNSIGNED NOT NULL,
  kind ENUM('present','debit') NOT NULL DEFAULT 'present',
  debit_unit_id INT UNSIGNED NULL DEFAULT NULL,
  marked_by INT UNSIGNED NOT NULL,
  marked_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_attendance (stay_id, duty_date_id),
  UNIQUE KEY uq_attendance_unit (debit_unit_id),
  KEY idx_attendance_duty_date (duty_date_id),
  CONSTRAINT fk_attendance_stay
    FOREIGN KEY (stay_id) REFERENCES stays (id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_duty_date
    FOREIGN KEY (duty_date_id) REFERENCES duty_dates (id) ON DELETE CASCADE,
  CONSTRAINT fk_attendance_unit
    FOREIGN KEY (debit_unit_id) REFERENCES debit_units (id),
  CONSTRAINT fk_attendance_marked_by
    FOREIGN KEY (marked_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Внешние ключи с кольцевыми ссылками: добавляются, когда обе таблицы уже есть.
-- При удалении строки attendance (снятие оранжевой, отмена даты) половинка
-- автоматически освобождается от ссылки на квадрат.
ALTER TABLE debit_units
  ADD CONSTRAINT fk_debit_units_spent_attendance
    FOREIGN KEY (spent_attendance_id) REFERENCES attendance (id) ON DELETE SET NULL,
  ADD CONSTRAINT fk_debit_units_fine
    FOREIGN KEY (fine_id) REFERENCES fines (id) ON DELETE SET NULL;

-- ============================================================
-- Журнал баланса половинок (экран «История списаний»).
-- Источник истины для баланса — число свободных debit_units;
-- balance_after пишется по нему же в той же транзакции.
-- ============================================================
CREATE TABLE balance_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  resident_id INT UNSIGNED NOT NULL,
  type ENUM('credit','spend','unspend','fine','date_return') NOT NULL,
  delta INT NOT NULL,
  comment TEXT NULL DEFAULT NULL,
  duty_date DATE NULL DEFAULT NULL,
  balance_after INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_balance_log_resident (resident_id, id),
  KEY idx_balance_log_created_by (created_by),
  CONSTRAINT fk_balance_log_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE,
  CONSTRAINT fk_balance_log_created_by
    FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Мероприятия
-- ============================================================
CREATE TABLE events (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  title VARCHAR(255) NOT NULL,
  event_date DATE NOT NULL,
  is_offsite TINYINT(1) NOT NULL DEFAULT 0,
  created_by INT UNSIGNED NOT NULL,
  deleted_at DATETIME NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_events_date (event_date),
  KEY idx_events_created_by (created_by),
  CONSTRAINT fk_events_created_by
    FOREIGN KEY (created_by) REFERENCES users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE event_participants (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  event_id INT UNSIGNED NOT NULL,
  resident_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_event_participants (event_id, resident_id),
  KEY idx_event_participants_resident (resident_id),
  CONSTRAINT fk_event_participants_event
    FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE,
  CONSTRAINT fk_event_participants_resident
    FOREIGN KEY (resident_id) REFERENCES residents (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Журнал действий
-- ============================================================
CREATE TABLE audit_log (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id INT UNSIGNED NULL DEFAULT NULL,
  action VARCHAR(64) NOT NULL,
  entity VARCHAR(64) NOT NULL,
  entity_id INT UNSIGNED NULL DEFAULT NULL,
  data_before JSON NULL DEFAULT NULL,
  data_after JSON NULL DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_audit_log_user (user_id),
  KEY idx_audit_log_entity (entity, entity_id),
  KEY idx_audit_log_created (created_at),
  CONSTRAINT fk_audit_log_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Идемпотентность запросов (защита от двойного нажатия)
-- ============================================================
CREATE TABLE requests (
  request_id VARCHAR(64) NOT NULL,
  user_id INT UNSIGNED NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (request_id),
  KEY idx_requests_created (created_at),
  CONSTRAINT fk_requests_user
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================
-- Наполнение справочника должностей
-- ============================================================
INSERT INTO positions (code, name, needs_floor) VALUES
  ('floor_head',    'Староста этажа',      1),
  ('floor_deputy',  'Зам старосты этажа',  1),
  ('cultural',      'Культмасс',           0),
  ('sanbyt',        'Санбыт',              0),
  ('mood',          'МООД',                0),
  ('secretary',     'Секретарь',           0),
  ('chairman',      'Председатель',        0),
  ('vice_chairman', 'Зам председателя',    0),
  ('sports',        'Спортивный',          0),
  ('print',         'Печатный',            0),
  ('educator',      'Воспитатель',         0);

-- ============================================================
-- Первый админ: добавляется в базу вручную.
-- Раскомментируйте и подставьте реальные значения:
-- INSERT INTO users (tg_id, last_name, first_name, is_admin)
-- VALUES (123456789, 'Иванов', 'Иван', 1);
-- ============================================================
