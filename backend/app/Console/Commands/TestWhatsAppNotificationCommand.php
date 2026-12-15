<?php

namespace App\Console\Commands;

use App\Services\WhatsAppNotificationService;
use Illuminate\Console\Command;

class TestWhatsAppNotificationCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'whatsapp:test {phone : Número de teléfono celular (ej: 3106080402)} {--message= : Mensaje personalizado de prueba} {--template= : Nombre de plantilla Meta a enviar (ej: reserva_confirmada)} {--lang= : Código de idioma de la plantilla (ej: es_CO, es)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Envía un mensaje de prueba de WhatsApp vía Meta Cloud API oficial o driver log';

    public function __construct(
        protected WhatsAppNotificationService $whatsAppService
    ) {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $phone = $this->argument('phone');
        $customMessage = $this->option('message');
        $template = $this->option('template');

        $driver = $this->whatsAppService->resolveDriver();
        $this->info("Iniciando prueba de WhatsApp...");
        $this->info("Driver activo: [{$driver}]");
        $this->info("Destinatario: {$phone}");

        if ($driver === 'meta') {
            $this->line("Consultando estado de la cuenta en Meta Graph API...");
            $status = $this->whatsAppService->getMetaAccountStatus();

            if (! $status['connected']) {
                $this->error("❌ {$status['message']}");
                return self::FAILURE;
            }

            $this->info("✅ Número: {$status['display_phone_number']} | Nombre verificado: {$status['verified_name']} | Calidad: {$status['quality_rating']}");

            if ($template) {
                $this->line("Enviando plantilla '{$template}'...");
                $params = match ($template) {
                    'cita_pendiente_confirmacion' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->locale('es')->isoFormat('dddd D [de] MMMM'),
                        '10:00',
                        'La Belle Nails Bogotá (Bogotá)',
                        'https://labellenailsbog.com/reserva/confirmar/PA-261125-ABCD?token=test-token',
                    ],
                    'confirmacion_cita', 'reserva_confirmada' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        'https://labellenailsbog.com',
                    ],
                    'recordatorio_cita_24h' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        '$25.000 COP',
                        'https://labellenailsbog.com',
                    ],
                    'cita_reagendada' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDays(2)->format('d/m/Y') . ' a las 03:00 PM',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        'https://labellenailsbog.com',
                    ],
                    'cita_cancelada' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        'Cancelación solicitada por la clienta',
                        'https://labellenailsbog.com',
                    ],
                    'cita_confirmada_abono' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        '$25.000 COP',
                        'https://labellenailsbog.com',
                    ],
                    'novedad_comprobante_cita' => [
                        'Cami',
                        'Manicura Semipermanente',
                        'El comprobante no es legible',
                        'https://labellenailsbog.com',
                    ],
                    'cita_recibida' => [
                        'Cami',
                        'Manicura Semipermanente',
                        now()->addDay()->format('d/m/Y') . ' a las 10:00 AM',
                        '$30.000 COP',
                        'https://labellenailsbog.com',
                    ],
                    default => ['Cami', 'Servicio', 'Mañana', 'https://labellenailsbog.com'],
                };
                $result = $this->whatsAppService->sendTemplateViaMetaWithDetails($phone, $template, $params, $this->option('lang'));
                return $this->report($result);
            }
        }

        $message = $customMessage ?: "Mensaje de prueba del sistema de agendamiento CitaClave enviado vía [{$driver}].\n\nFecha y hora: " . now()->format('d/m/Y H:i:s');

        $this->line("Enviando mensaje de texto...");
        $result = $this->whatsAppService->sendTextMessageWithDetails($phone, $message);

        return $this->report($result);
    }

    protected function report(array $result): int
    {
        if ($result['success']) {
            $this->info("✅ {$result['message']}");
            return self::SUCCESS;
        }

        $this->error("❌ {$result['message']}");
        return self::FAILURE;
    }
}
