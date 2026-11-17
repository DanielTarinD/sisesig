<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OfflinePatientSync extends Model
{
    protected $fillable = ['client_uuid', 'patient_id', 'user_id'];
}
