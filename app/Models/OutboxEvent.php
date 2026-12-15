<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Évènement à envoyer à ZUKO (voir App\Services\ZukoEvents). */
class OutboxEvent extends Model
{
    protected $fillable = ['uuid', 'room_id', 'event', 'url', 'payload', 'attempts', 'next_attempt_at', 'sent_at', 'failed_at', 'last_error'];

    protected function casts(): array
    {
        return ['next_attempt_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime'];
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return (array) json_decode($this->payload, true);
    }

    /** Pas encore parti, et pas abandonné après 10 essais. */
    public function scopePending(Builder $query): Builder
    {
        return $query->whereNull('sent_at')->whereNull('failed_at');
    }
}
