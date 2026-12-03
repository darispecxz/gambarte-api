CREATE TABLE IF NOT EXISTS pos_facturacion_pendiente (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    tipo_referencia VARCHAR(30) NOT NULL,
    id_referencia INT NOT NULL,
    id_tipo_operacion INT NOT NULL,
    id_agencia INT NOT NULL,
    login_usuario VARCHAR(100) NOT NULL,
    cambio_json LONGTEXT NOT NULL,
    cliente_json LONGTEXT NOT NULL,
    fecha_operacion DATETIME NOT NULL,
    estado ENUM('PENDIENTE_CONFIGURACION', 'FACTURADA') NOT NULL DEFAULT 'PENDIENTE_CONFIGURACION',
    intentos INT UNSIGNED NOT NULL DEFAULT 0,
    ultimo_error VARCHAR(1000) NULL,
    created_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
    updated_at DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    UNIQUE KEY uq_pos_facturacion_pendiente (tipo_referencia, id_referencia, id_tipo_operacion),
    KEY idx_pos_facturacion_pendiente_estado (estado, created_at),
    KEY idx_pos_facturacion_pendiente_agencia (id_agencia, estado)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
