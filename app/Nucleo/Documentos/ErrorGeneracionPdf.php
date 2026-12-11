<?php

namespace App\Nucleo\Documentos;

use RuntimeException;

/**
 * Falla al renderizar o almacenar un PDF (Chrome no disponible, timeout, vista inexistente).
 */
final class ErrorGeneracionPdf extends RuntimeException {}
