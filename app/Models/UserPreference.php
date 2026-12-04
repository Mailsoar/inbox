<?php

namespace App\Models;

use App\Models\Concerns\MatchesEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserPreference extends Model
{
    use HasFactory, MatchesEmail;

    protected $fillable = [
        'email',
        'language',
        'preferences',
    ];

    protected $casts = [
        'preferences' => 'array',
    ];
}
