<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DashboardWidgetUser extends Model
{
    protected $table = 'dashboard_widget_users';

    protected $fillable = [
        'user_id',
        'dashboard_widget_id',
        'visible',
        'orden',
        'ancho',
    ];

    protected function casts(): array
    {
        return [
            'visible' => 'boolean',
            'orden' => 'integer',
            'ancho' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function widget(): BelongsTo
    {
        return $this->belongsTo(DashboardWidget::class, 'dashboard_widget_id');
    }
}
