<?php

namespace App\Console\Commands;

use App\Mail\PortalCampanaAutogestionMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class PortalCampanaAutogestionPrueba extends Command
{
    protected $signature = 'portal:campana-autogestion-prueba
                            {--email= : Única dirección de prueba}
                            {--enviar : Enviar realmente el correo de prueba}';

    protected $description = 'Genera la vista previa de la campaña de Autogestión y permite enviar un único correo de prueba';

    public function handle(): int
    {
        $base = rtrim((string) config('portal.base_url'), '/');
        $partes = parse_url($base);

        if (! filter_var($base, FILTER_VALIDATE_URL) || ! is_array($partes)
            || ! in_array($partes['scheme'] ?? '', ['http', 'https'], true)
            || isset($partes['user']) || isset($partes['pass'])
            || isset($partes['query']) || isset($partes['fragment'])) {
            $this->error('PORTAL_URL no contiene una URL de portal válida.');

            return self::FAILURE;
        }

        $urlVideo = $base . route('portal.video', [], false);
        $urlVista = $base . '/autogestion-media/gei-autogestion-vista-previa.gif';
        $urlActivacion = $base . route('portal.activacion.solicitar', [], false);
        $urlIngreso = $base . route('portal.login', [], false);

        $mail = new PortalCampanaAutogestionMail($urlVideo, $urlVista, $urlActivacion, $urlIngreso);

        $archivo = storage_path('app/gei-campana-autogestion-vista-previa.html');

        if (file_put_contents($archivo, $mail->render(), LOCK_EX) === false) {
            $this->error('No se pudo guardar la vista previa.');

            return self::FAILURE;
        }

        $this->info('Vista previa: ' . $archivo);
        $this->line('Video: ' . $urlVideo);
        $this->line('Activación: ' . $urlActivacion);
        $this->line('Ingreso: ' . $urlIngreso);

        if (! $this->option('enviar')) {
            $this->info('MODO VISTA PREVIA: no se envió ningún correo.');

            return self::SUCCESS;
        }

        $email = trim((string) $this->option('email'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Indicá una única dirección válida mediante --email.');

            return self::FAILURE;
        }

        if (($partes['scheme'] ?? '') !== 'https'
            || ! config('portal.solicitud_publica_enabled')
            || ! is_file(public_path('autogestion-media/gei-autogestion-video.mp4'))
            || ! is_file(public_path('autogestion-media/gei-autogestion-vista-previa.gif'))) {
            $this->error('Antes de enviar, verificá HTTPS, la solicitud pública y los archivos del video.');

            return self::FAILURE;
        }

        Mail::to($email)->send($mail);
        $this->info('Correo de prueba entregado al transporte configurado: ' . $email);

        return self::SUCCESS;
    }
}
