<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MovimientoSobranteFaltante extends Model
{
    protected $table = 'movimientos_sobrantes_faltantes';

    protected $fillable = [
        'user_id',
        'turno_islero_id',
        'tipo',
        'valor',
        'efecto_saldo',
        'saldo_anterior',
        'saldo_nuevo',
        'caja_id',
        'medio_pago',
        'observacion',
        'registrado_por',
        'fecha_movimiento',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'efecto_saldo' => 'decimal:2',
            'saldo_anterior' => 'decimal:2',
            'saldo_nuevo' => 'decimal:2',
            'fecha_movimiento' => 'datetime',
        ];
    }

    public function empleado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function turnoIslero(): BelongsTo
    {
        return $this->belongsTo(TurnoIslero::class, 'turno_islero_id');
    }

    public function caja(): BelongsTo
    {
        return $this->belongsTo(Caja::class, 'caja_id');
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por');
    }
}
