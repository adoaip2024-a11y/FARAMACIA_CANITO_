<?php

/**
 * Política versionada: sin aprobaciones implícitas ni identificadores copiados entre entornos.
 * Cada entorno se aprueba con sus ID reales mediante: php artisan presentaciones:politica --aprobar
 *
 * @var array{version: string, entornos: list<array{
 *     host: string, port: int, database: string, server_id: int,
 *     productos: array<int, array{
 *         id_forma_farmaceutica: int, id_unidad_base: int, tipo_envase_primario: string,
 *         presentaciones: array<int, array{
 *             operaciones: list<'compra'|'venta'>, permite_fraccionamiento: bool,
 *             factor_conversion_base: string, id_unidad_fraccionamiento: int|null
 *         }>
 *     }>
 * }>} $politica
 */
$politica = [
    'version' => '1.0.0',
    'entornos' => [],
];

return $politica;
