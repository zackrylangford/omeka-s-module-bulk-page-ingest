<?php
namespace BulkPageIngest\Service;

/**
 * Canvas sidecars, as this module reads them.
 *
 * A IIIF derivative pipeline is expected to record each canvas's exact pixel
 * dimensions alongside the images, because Omeka records them nowhere. The PDF
 * builder needs them to size each page and to ask the Image API for the right
 * long edge; without them a landscape spread is letterboxed onto a portrait
 * sheet.
 *
 * This is the only place the optional PDF feature reaches outside Omeka for
 * data. The URL shape and JSON schema it expects are written down in the README
 * so that a different pipeline can satisfy them — nothing here depends on how
 * they are produced.
 */
final class Sidecar
{
    /** Fetch one sidecar, or null when it does not exist yet. */
    public static function fetch(string $iiifBase, string $storageId, string $namespace = 'omeka'): ?array
    {
        // The namespace segment is the derivative pipeline's resolver prefix.
        $url = sprintf(
            '%s/%s/%s/canvases.json',
            rtrim($iiifBase, '/'),
            trim($namespace, '/'),
            $storageId
        );

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FOLLOWLOCATION => true,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $status !== 200) {
            return null;
        }

        $data = json_decode((string) $body, true);
        if (!is_array($data) || empty($data['canvases']) || !is_array($data['canvases'])) {
            return null;
        }

        return $data;
    }
}
