<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AplicacionAbonoPrestamo extends Model
{
    protected $table = 'aplicaciones_abono_prestamo';

    protected $fillable = [
        'abono_cartera_id',
        'prestamo_cliente_id',
        'valor_aplicado',
    ];

    protected function casts(): array
    {
        return [
            'valor_aplicado' => 'decimal:2',
        ];
    }

    public function abono(): BelongsTo
    {
        return $this->belongsTo(AbonoCartera::class, 'abono_cartera_id');
    }

    public function prestamo(): BelongsTo
    {
        return $this->belongsTo(PrestamoCliente::class, 'prestamo_cliente_id');
    }
}
