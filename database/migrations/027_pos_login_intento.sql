-- ============================================================
-- GambartePOS — Protección de login (rate limit + bloqueo)
-- Ejecutar contra: u752765750_cgr
-- Fecha: 2026-12-02
--
-- Registra cada intento de autenticación para aplicar un límite por IP y por
-- usuario (p. ej. 5 fallos en 15 min) y dejar traza de los bloqueos.
-- ============================================================

CREATE TABLE IF NOT EXISTS pos_login_intento (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ip VARCHAR(45) NOT NULL,
    usuario VARCHAR(100) NOT NULL,
    exito TINYINT(1) NOT NULL DEFAULT 0,
    bloqueado TINYINT(1) NOT NULL DEFAULT 0 COMMENT '1 = el intento fue rechazado por estar bloqueado',
    user_agent VARCHAR(255) NULL,
    creado DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_ip_creado (ip, creado),
    KEY idx_usuario_creado (usuario, creado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
