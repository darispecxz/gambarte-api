-- Cola de sincronización diferida con Chile (ws.php).
-- Cuando el pago/preproceso/confirmación/reversión no puede notificarse a Chile
-- en línea (sync pausado, timeout, error de conexión o respuesta de error),
-- el intento se encola aquí y lo reprocesa reintentarSyncChile().
CREATE TABLE IF NOT EXISTS pos_sync_chile_pendiente (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tipo VARCHAR(30) NOT NULL,
    codigo INT NOT NULL,
    payload LONGTEXT NOT NULL,
    estado ENUM('pendiente', 'completado', 'fallido') NOT NULL DEFAULT 'pendiente',
    intentos INT UNSIGNED NOT NULL DEFAULT 0,
    max_intentos INT UNSIGNED NOT NULL DEFAULT 5,
    ultimo_error VARCHAR(1000) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    completed_at DATETIME NULL,
    KEY idx_pos_sync_chile_pendiente_estado (estado, created_at),
    KEY idx_pos_sync_chile_pendiente_codigo (codigo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
