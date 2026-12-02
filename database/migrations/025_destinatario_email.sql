-- Correo operativo del beneficiario, necesario para depósitos y transferencias.
ALTER TABLE destinatario
    ADD COLUMN email VARCHAR(255) NULL AFTER celular;
