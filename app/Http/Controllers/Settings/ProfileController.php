<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Borrar la propia cuenta está deshabilitado: una cuenta del personal no se elimina desde el perfil.
     * La baja pasa por Seguridad (DarDeBajaUsuario: revoca cajas, dispositivos, tokens y deja la cartera
     * pendiente de traspaso, con auditoría). La ruta se conserva para que la UI reciba un 403 claro.
     */
    public function destroy(ProfileDeleteRequest $request): never
    {
        abort(403, 'Tu cuenta no se puede eliminar desde aquí. Si ya no vas a usar el sistema, pide a tu administrador que te dé de baja.');
    }
}
