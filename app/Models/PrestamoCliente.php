<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PrestamoCliente extends Model
{
    protected $table = 'prestamos_clientes';

    protected $fillable = [
        'numero',
        'cliente_id',
        'user_id',
        'turno_islero_id',
        'caja_id',
        'medio_pago',
        'valor_original',
        'saldo_pendiente',
        'estado',
        'observacion',
        'fecha_prestamo',
        'fecha_anulacion',
        'user_anulacion_id',
        'motivo_anulacion',
    ];

    protected function casts(): array
    {
        return [
            'valor_original' => 'decimal:2',
            'saldo_pendiente' => 'decimal:2',
            'fecha_prestamo' => 'datetime',
            'fecha_anulacion' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class, 'cliente_id');
    }

    public function usuario(): BelongsTo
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

    public function usuarioAnulacion(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_anulacion_id');
    }

    public function aplicaciones(): HasMany
    {
        return $this->hasMany(AplicacionAbonoPrestamo::class, 'prestamo_cliente_id');
    }
}
