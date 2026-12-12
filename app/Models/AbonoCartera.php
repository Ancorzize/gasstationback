<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AbonoCartera extends Model
{
    protected $table = 'abonos_cartera';

    protected $fillable = [
        'cliente_id',
        'caja_id',
        'fecha_abono',
        'valor',
        'medio_pago',
        'observacion',
        'estado',
        'user_id',
        'turno_islero_id',
        'fecha_aplicacion',
        'user_aplicacion_id',
    ];

    protected $casts = [
        'fecha_abono' => 'date',
        'valor' => 'decimal:2',
        'fecha_aplicacion' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function userAplicacion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_aplicacion_id');
    }

    public function turnoIslero(): BelongsTo
    {
        return $this->belongsTo(TurnoIslero::class, 'turno_islero_id');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(
            AbonoCarteraDetalle::class
        );
    }

    public function aplicacionesSaldoInicial(): HasMany
    {
        return $this->hasMany(
            AplicacionAbonoSaldoInicial::class,
            'abono_cartera_id'
        );
    }

    public function aplicacionesPrestamo(): HasMany
    {
        return $this->hasMany(
            AplicacionAbonoPrestamo::class,
            'abono_cartera_id'
        );
    }

    public function anticipo(): HasOne
    {
        return $this->hasOne(AnticipoCliente::class, 'abono_cartera_id');
    }
}
