<?php

namespace App\Console\Commands;

use App\Models\DocumentoVersion;
use App\Services\Graph\GraphAccessTokenProvider;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Repara los archivos que el SGI publicó en SharePoint sin extensión.
 *
 * Causa: PublishDocumentoVersion decidía si el nombre manual "ya traía
 * extensión" con pathinfo(), que toma todo lo que va tras el último punto.
 * Con nombres como "Rev.07 V3382026" creía que la extensión era
 * "07 V3382026" y subía el archivo sin ".pdf", así que SharePoint no lo
 * podía abrir y la liga guardada daba 404.
 *
 * Solo toca versiones que el sistema publicó (tienen sp_item_id y
 * archivo_storage, de donde se toma la extensión real). Renombra el
 * elemento en SharePoint (el item_id no cambia) y guarda la nueva webUrl.
 * El cambio de sp_web_url queda en la auditoría como "Sistema".
 *
 * Si ya existe en la carpeta un archivo con el nombre corregido (por
 * ejemplo, una copia que alguien subió a mano), Graph responde 409 y se
 * omite: hay que resolver ese duplicado con SGI y volver a correr.
 */
class SharePointRepararExtensiones extends Command
{
    protected $signature = 'sharepoint:reparar-extensiones {--dry-run : Solo lista lo que se renombraría, sin modificar nada}';

    protected $description = 'Agrega la extensión faltante a los archivos publicados por el SGI en SharePoint y actualiza su liga';

    public function handle(GraphAccessTokenProvider $tokens): int
    {
        $simulacion = (bool) $this->option('dry-run');
        $driveDefault = config('sharepoint.drive_id');

        $versiones = DocumentoVersion::query()
            ->whereNotNull('sp_item_id')
            ->whereNotNull('archivo_storage')
            ->orderBy('id')
            ->get();

        $this->info(($simulacion ? '[SIMULACIÓN] ' : '') . "Revisando {$versiones->count()} versiones publicadas por el sistema...");

        $porReparar = 0;
        $reparadas = 0;
        $conflictos = 0;
        $errores = 0;

        foreach ($versiones as $version) {
            $extension = strtolower(pathinfo($version->archivo_storage, PATHINFO_EXTENSION));

            if ($extension === '') {
                continue;
            }

            $drive = $version->sp_drive_id ?: $driveDefault;

            $graph = Http::withToken($tokens->getToken())
                ->acceptJson()
                ->baseUrl('https://graph.microsoft.com/v1.0');

            $item = $graph->get("/drives/{$drive}/items/{$version->sp_item_id}");

            if ($item->failed()) {
                $this->error("Versión {$version->id}: no se pudo leer el archivo en SharePoint (HTTP {$item->status()}).");
                Log::error('[sharepoint:reparar-extensiones] No se pudo leer el elemento.', [
                    'documento_version_id' => $version->id,
                    'status' => $item->status(),
                    'body' => $item->body(),
                ]);
                $errores++;
                continue;
            }

            $nombre = (string) $item->json('name');

            // Ya termina en su extensión real: no hay nada que hacer.
            if (str_ends_with(mb_strtolower($nombre), '.' . $extension)) {
                continue;
            }

            $nuevoNombre = "{$nombre}.{$extension}";
            $porReparar++;

            $this->line("Versión {$version->id}: \"{$nombre}\"  →  \"{$nuevoNombre}\"");

            if ($simulacion) {
                continue;
            }

            $respuesta = $graph->patch("/drives/{$drive}/items/{$version->sp_item_id}", [
                'name' => $nuevoNombre,
            ]);

            if ($respuesta->status() === 409) {
                $this->warn("  Omitida: ya existe un archivo llamado \"{$nuevoNombre}\" en esa carpeta (posible copia manual). Resolver con SGI.");
                $conflictos++;
                continue;
            }

            if ($respuesta->failed()) {
                $this->error("  Error al renombrar (HTTP {$respuesta->status()}).");
                Log::error('[sharepoint:reparar-extensiones] No se pudo renombrar.', [
                    'documento_version_id' => $version->id,
                    'status' => $respuesta->status(),
                    'body' => $respuesta->body(),
                ]);
                $errores++;
                continue;
            }

            $version->update(['sp_web_url' => $respuesta->json('webUrl')]);
            $reparadas++;

            Log::info('[sharepoint:reparar-extensiones] Archivo renombrado.', [
                'documento_version_id' => $version->id,
                'antes' => $nombre,
                'despues' => $nuevoNombre,
            ]);
        }

        $this->newLine();

        if ($simulacion) {
            $this->info("Simulación terminada: {$porReparar} archivo(s) por reparar, {$errores} error(es) de lectura. No se modificó nada.");
        } else {
            $this->info("Listo: {$reparadas} reparado(s), {$conflictos} omitido(s) por duplicado, {$errores} error(es).");
        }

        return self::SUCCESS;
    }
}