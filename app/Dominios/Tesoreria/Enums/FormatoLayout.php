<?php

namespace App\Dominios\Tesoreria\Enums;

enum FormatoLayout: string
{
    case Csv = 'csv';
    case Xlsx = 'xlsx';
}
