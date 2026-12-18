<?php

return [

    // Mismo mensaje si el correo no existe, la contraseña no coincide o la cuenta no puede entrar:
    // nunca revela si una cuenta existe ni su estado (docs/seguridad.md, "Inicio de sesión").
    'failed' => 'Correo o contraseña incorrectos.',
    'password' => 'La contraseña no es correcta.',
    'throttle' => 'Hiciste demasiados intentos. Espera :seconds segundos y vuelve a intentarlo.',
    'throttle_minutes' => 'Hiciste demasiados intentos. Espera :minutes minutos y vuelve a intentarlo.',

];
