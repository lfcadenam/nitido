<?php

namespace App\Enums;

enum ServiceCategory: string
{
    case LAVADO_INTEGRAL = 'LAVADO_INTEGRAL';         // Desarme completo, interiores y vapor
    case VAPOR_DESINFECCION = 'VAPOR_DESINFECCION';   // Higienización y desinfección a vapor
    case COMBOS = 'COMBOS';                           // Combos y paquetes (2+ cascos)
    case EXPRESS = 'EXPRESS';                         // Limpieza rápida exterior y visor
    case ACCESORIOS = 'ACCESORIOS';                   // Visores, guantes y accesorios moto

    public function label(): string
    {
        return match ($this) {
            self::LAVADO_INTEGRAL => 'Lavado Integral',
            self::VAPOR_DESINFECCION => 'Desinfección a Vapor',
            self::COMBOS => 'Combos',
            self::EXPRESS => 'Express',
            self::ACCESORIOS => 'Visores y Accesorios',
        };
    }
}
