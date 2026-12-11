@extends('correos.layout')

@section('contenido')
    <h1 style="margin:0 0 16px 0; font-family:Arial, Helvetica, sans-serif; font-size:22px; line-height:28px; color:#0b1e21;">{{ $asunto }}</h1>
    <div style="height:3px; width:48px; background-color:#006762; border-radius:2px; margin:0 0 20px 0;"></div>
    {{-- cuerpoHtml ya viene escapado por completo (htmlspecialchars + nl2br) en CorreoNotificacion. --}}
    <p style="margin:0; font-family:Arial, Helvetica, sans-serif; font-size:15px; line-height:24px; color:#0b1e21;">{!! $cuerpoHtml !!}</p>
@endsection

@section('pie')
    @if ($esTransaccional)
        Este es un aviso de servicio sobre tus operaciones con {{ $empresa }}; se envía aunque no recibas comunicaciones comerciales.
    @else
        Recibes este mensaje porque autorizaste comunicaciones de {{ $empresa }}. Puedes ajustar tus preferencias desde la app.
    @endif
    <br>Por tu seguridad, {{ $empresa }} nunca te pedirá contraseñas ni códigos por correo.
@endsection
