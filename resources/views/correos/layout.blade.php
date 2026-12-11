{{-- Diseño base de correos CoreLana: tablas + estilos en línea (compatibilidad con clientes de correo), sin CDNs externos. --}}
<!DOCTYPE html>
<html lang="es" xmlns="http://www.w3.org/1999/xhtml">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="x-apple-disable-message-reformatting">
    <meta name="color-scheme" content="light">
    <title>{{ $asunto }}</title>
    <style>
        @media only screen and (max-width: 620px) {
            .contenedor { width: 100% !important; }
            .relleno { padding-left: 20px !important; padding-right: 20px !important; }
        }
    </style>
</head>
<body style="margin:0; padding:0; background-color:#f7fbfb; -webkit-text-size-adjust:100%;">
    <div style="display:none; max-height:0; overflow:hidden; mso-hide:all;">{{ \Illuminate\Support\Str::limit($cuerpoTexto, 120) }}</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#f7fbfb;">
        <tr>
            <td align="center" style="padding:24px 12px;">
                <table role="presentation" class="contenedor" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px; max-width:600px;">
                    <tr>
                        <td class="relleno" style="background-color:#0f2a2e; border-radius:12px 12px 0 0; padding:20px 32px;">
                            <table role="presentation" cellpadding="0" cellspacing="0" border="0">
                                <tr>
                                    <td style="width:36px; height:36px; background-color:#5eead4; border-radius:8px; text-align:center; vertical-align:middle; font-family:Arial, Helvetica, sans-serif; font-size:15px; font-weight:bold; color:#0f2a2e;">CL</td>
                                    <td style="padding-left:12px; font-family:Arial, Helvetica, sans-serif; font-size:17px; font-weight:bold; color:#e9f0f0;">{{ $empresa }}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td class="relleno" style="background-color:#ffffff; padding:32px; border-left:1px solid #dbe7e7; border-right:1px solid #dbe7e7;">
                            @yield('contenido')
                        </td>
                    </tr>
                    <tr>
                        <td class="relleno" style="background-color:#eef5f5; border:1px solid #dbe7e7; border-top:0; border-radius:0 0 12px 12px; padding:18px 32px; font-family:Arial, Helvetica, sans-serif; font-size:12px; line-height:18px; color:#57676a;">
                            @yield('pie')
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
