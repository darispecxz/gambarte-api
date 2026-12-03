-- ============================================================
-- GambartePOS — Sesión deslizante de cajeros (access + refresh)
-- Ejecutar contra: u752765750_cgr
-- Fecha: 2026-12-02
--
-- Soporta:
--   * Rotación de refresh token (cada renovación invalida el anterior).
--   * Detección de reutilización (robo de cookie) -> revoca la familia.
--   * Revocación por logout, cambio de clave, cambio de rol, baja o incidente.
--   * Registro de usuario, sesión, IP, emisión, última actividad,
--     vencimiento absoluto y revocación.
-- ============================================================

CREATE TABLE IF NOT EXISTS pos_sesion_auth (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    sid CHAR(36) NOT NULL COMMENT 'Identificador de familia de sesión (constante entre rotaciones)',
    jti CHAR(36) NOT NULL COMMENT 'Identificador del refresh token vigente (rota en cada renovación)',
    cod_usuario BIGINT NOT NULL,
    id_agencia INT NOT NULL,
    id_rol INT NOT NULL,
    fec_cambio_clave DATETIME NULL COMMENT 'Snapshot de usuario.fec_ult_cambio_clave al emitir; si cambia -> revoca',
    ip VARCHAR(45) NOT NULL,
    user_agent VARCHAR(255) NULL,
    creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'Emisión / inicio de sesión',
    ultima_actividad DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expira_absoluto DATETIME NOT NULL COMMENT 'Tope absoluto (login + JWT_ABSOLUTE_TTL)',
    revocado_en DATETIME NULL,
    revocado_motivo VARCHAR(60) NULL COMMENT 'logout | reuse | clave | rol | baja | incidente | idle | absoluto',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uk_sid (sid),
    KEY idx_jti (jti),
    KEY idx_usuario (cod_usuario),
    KEY idx_vigencia (revocado_en, expira_absoluto)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
