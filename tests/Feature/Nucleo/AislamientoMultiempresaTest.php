<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class NotaPruebaTenancy extends Model
{
    use PerteneceAEmpresa;

    protected $table = 'notas_prueba_tenancy';

    protected $guarded = [];
}

beforeEach(function () {
    Schema::create('notas_prueba_tenancy', function (Blueprint $t) {
        $t->id();
        $t->foreignId('empresa_id')->constrained('empresas');
        $t->string('texto');
        $t->timestamps();
    });

    $this->a = Empresa::factory()->create();
    $this->b = Empresa::factory()->create();
    $this->ctx = app(ContextoEmpresa::class);
});

it('falla cerrado cuando no hay empresa en contexto', function () {
    $this->ctx->limpiar();
    NotaPruebaTenancy::query()->count();
})->throws(SinContextoEmpresa::class);

it('cada empresa solo ve sus propios registros', function () {
    $this->ctx->ejecutarEn($this->a->id, fn () => NotaPruebaTenancy::create(['texto' => 'de A']));
    $this->ctx->ejecutarEn($this->b->id, fn () => NotaPruebaTenancy::create(['texto' => 'de B']));

    $vistosPorA = $this->ctx->ejecutarEn($this->a->id, fn () => NotaPruebaTenancy::pluck('texto')->all());

    expect($vistosPorA)->toBe(['de A']);
});

it('impide crear registros en otra empresa o moverlos entre empresas', function () {
    $this->ctx->establecer($this->a->id);

    expect(fn () => NotaPruebaTenancy::create(['texto' => 'x', 'empresa_id' => $this->b->id]))->toThrow(SinContextoEmpresa::class);

    $nota = NotaPruebaTenancy::create(['texto' => 'y']);
    $nota->empresa_id = $this->b->id;

    expect(fn () => $nota->save())->toThrow(SinContextoEmpresa::class);
});

it('no permite leer por id un registro de otra empresa', function () {
    $idDeB = $this->ctx->ejecutarEn($this->b->id, fn () => NotaPruebaTenancy::create(['texto' => 'secreto'])->id);

    $encontrado = $this->ctx->ejecutarEn($this->a->id, fn () => NotaPruebaTenancy::find($idDeB));

    expect($encontrado)->toBeNull();
});
