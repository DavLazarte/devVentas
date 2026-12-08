<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PushSubscription extends Model
{
    protected $table = 'push_subscriptions';

    protected $fillable = [
        'endpoint_hash',
        'endpoint',
        'p256dh',
        'auth',
        'audience',
        'user_id',
        'id_local',
        'user_agent',
    ];
}
