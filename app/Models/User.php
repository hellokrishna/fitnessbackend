<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable implements MustVerifyEmail, \Laravel\Passkeys\Contracts\PasskeyUser
{
    use HasFactory, Notifiable, \Laravel\Passkeys\PasskeyAuthenticatable;

    // role and status are deliberately not mass assignable
    protected $fillable = ['name', 'email', 'password', 'phone'];

    protected $hidden = ['password', 'remember_token', 'photo_path'];

    /** People type only their 10-digit mobile number; it is stored with Nepal's +977 so text messages can be sent. */
    public static function normalizePhone(mixed $phone): ?string
    {
        $phone = preg_replace('/[\s\-()]/', '', is_string($phone) ? $phone : '');

        return $phone === '' ? null : preg_replace('/^(?:977)?(9\d{9})$/', '+977$1', $phone);
    }

    /** Changes with every upload, so browsers never show a replaced photo. */
    public function photoVersion(): string
    {
        return substr(md5((string) $this->photo_path), 0, 10);
    }

    public function photoUrl(): ?string
    {
        return $this->photo_path ? "/api/v1/photos/{$this->id}?v=".$this->photoVersion() : null;
    }

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed'];
    }

    public function trainer()
    {
        return $this->hasOne(TrainerProfile::class);
    }

    public function client()
    {
        return $this->hasOne(ClientProfile::class);
    }
}
