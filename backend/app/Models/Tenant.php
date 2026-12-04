<?php

namespace App\Models;

use Filament\Models\Contracts\HasCurrentTenantLabel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Tenant extends Model implements HasCurrentTenantLabel
{
    use HasFactory;

    protected $fillable = [
        'name',
        'short_name',
        'business_type',
        'slug',
        'domain',
        'phone',
        'whatsapp_number',
        'whatsapp_driver',
        'meta_phone_number_id',
        'meta_waba_id',
        'meta_access_token',
        'meta_verify_token',
        'email',
        'address',
        'city',
        'specialties',
        'google_review_url',
        'schedule_summary',
        'logo_path',
        'primary_color',
        'nequi_phone',
        'nequi_account_holder',
        'nequi_account_type',
        'nequi_qr_image',
        'bold_api_key',
        'bold_secret_key',
        'subscription_status',
        'plan_name',
        'max_appointments_per_month',
        'is_active',
        'reactivation_enabled',
        'reactivation_days',
        'post_service_followup_enabled',
        'post_service_delay_hours',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'max_appointments_per_month' => 'integer',
            'reactivation_enabled' => 'boolean',
            'reactivation_days' => 'integer',
            'post_service_followup_enabled' => 'boolean',
            'post_service_delay_hours' => 'integer',
        ];
    }

    public function getCurrentTenantLabel(): string
    {
        return 'Salón Especialista';
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(Service::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function workingSchedules(): HasMany
    {
        return $this->hasMany(WorkingSchedule::class);
    }

    public function blockedSlots(): HasMany
    {
        return $this->hasMany(BlockedSlot::class);
    }

    public function waitlists(): HasMany
    {
        return $this->hasMany(Waitlist::class);
    }

    public function getDisplayNameAttribute(): string
    {
        if (! empty($this->short_name)) {
            return $this->short_name;
        }

        $parts = explode(' ', trim($this->name));
        return count($parts) >= 2 ? $parts[0] . ' ' . $parts[1] : $this->name;
    }

    public function getWhatsappUrlAttribute(): string
    {
        $num = preg_replace('/\D/', '', $this->whatsapp_number ?: $this->phone ?: '3103248385');
        return 'https://wa.me/57' . $num;
    }

    /**
     * Determina si la pasarela Bold tiene API Key y Secret Key parametrizadas.
     */
    public function isBoldConfigured(): bool
    {
        $apiKey = $this->bold_api_key ?: config('payment.bold.api_key');
        $secretKey = $this->bold_secret_key ?: config('payment.bold.secret_key');

        return ! empty($apiKey)
            && ! empty($secretKey)
            && ! str_contains((string) $apiKey, 'sample')
            && ! str_contains((string) $secretKey, 'sample');
    }

    /**
     * Determina si el salón tiene credenciales de Meta WhatsApp Cloud API configuradas (propias o globales).
     */
    public function isMetaWhatsAppConfigured(): bool
    {
        $phoneId = $this->meta_phone_number_id ?: config('whatsapp.meta.phone_number_id');
        $token = $this->meta_access_token ?: config('whatsapp.meta.access_token');

        return ! empty($phoneId) && ! empty($token);
    }

    /**
     * Retorna la URL base del salón priorizando su dominio propio configurado.
     */
    public function getBaseUrl(): string
    {
        $rawDomain = trim((string) $this->domain);
        if ($rawDomain !== '') {
            $normalized = preg_match('#^https?://#i', $rawDomain)
                ? $rawDomain
                : 'https://' . ltrim($rawDomain, '/');

            return rtrim($normalized, '/');
        }

        return rtrim((string) config('app.url', url('/')), '/');
    }

    /**
     * Construye una URL absoluta bajo el dominio del salón (o URL base de la plataforma).
     */
    public function buildUrl(string $path = '/'): string
    {
        $base = $this->getBaseUrl();
        $cleanPath = '/' . ltrim($path, '/');

        return $cleanPath === '/' ? $base . '/' : $base . $cleanPath;
    }

    /**
     * Construye la URL pública del portal de reservas del salón.
     * Si no tiene dominio propio asignado, usa la ruta instantánea /s/{slug}.
     */
    public function buildBookingUrl(): string
    {
        if (trim((string) $this->domain) !== '') {
            return $this->getBaseUrl() . '/';
        }

        $base = rtrim((string) config('app.url', url('/')), '/');

        return ! empty($this->slug) ? "{$base}/s/{$this->slug}" : "{$base}/";
    }
}

