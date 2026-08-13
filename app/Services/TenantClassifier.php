<?php

namespace App\Services;

/**
 * Distingue licencias productivas de entornos de test/demo/desarrollo.
 *
 * El esquema legacy no tiene ningún flag de entorno, así que la única señal
 * disponible es el texto de tres columnas: licencia_nombre, licencia_base y
 * licencia_url.
 *
 * El criterio está calibrado para NO tener falsos positivos: preferimos
 * incluir una licencia dudosa (que después se ve en la tabla censal) antes
 * que borrar en silencio un cliente real del reporte. La contrapartida son
 * falsos negativos conocidos, como "Mini" / witwan_mini, que no traen ninguna
 * palabra de entorno y por lo tanto quedan dentro.
 */
class TenantClassifier
{
    /**
     * Palabras largas y específicas: si aparecen, es entorno. El riesgo de que
     * formen parte de un nombre comercial es despreciable.
     */
    private const ESPECIFICAS = 'desarrollo|testing|test|demo|training|staging|sandbox';

    /**
     * Palabras cortas y ambiguas. "dev" vive dentro de "Devoto" y "qa" puede
     * caer dentro de cualquier sigla, así que estas necesitan delimitación
     * explícita en vez de matchear como substring libre.
     */
    private const AMBIGUAS = 'dev|qa';

    /**
     * Nombre: la palabra tiene que estar suelta. En los casos reales siempre
     * lo está ("GRH dev", "Servir Desarrollo", "Be Fun Test"), así que exigir
     * delimitador no pierde nada y evita matchear "Devoto".
     */
    private const RE_NOMBRE = '/(?:^|[^a-z])(?:'.self::ESPECIFICAS.'|'.self::AMBIGUAS.')(?:[^a-z]|$)/i';

    /**
     * Base: el separador del esquema es "_" (witwan_tower_dev, witwan_demo).
     * Las específicas matchean como substring después del "_" — hace falta
     * para witwan_democl y witwan_trainingmorisan.
     */
    private const RE_BASE_ESPECIFICA = '/(?:^|_)(?:'.self::ESPECIFICAS.')/i';

    /**
     * Base + palabra ambigua: además de ir después de "_", tiene que terminar
     * ahí (fin de cadena, otro "_" o un dígito). Así witwan_med_dev2 dispara
     * y witwan_devoto no.
     */
    private const RE_BASE_AMBIGUA = '/(?:^|_)(?:'.self::AMBIGUAS.')(?:[0-9]|_|$)/i';

    /**
     * URL: en los hosts de desarrollo la palabra viene pegada (witwandev,
     * mybedsdev, secontur-t1dev, testi, democl), así que acá las específicas
     * matchean como substring libre dentro del primer label.
     */
    private const RE_URL_ESPECIFICA = '/(?:'.self::ESPECIFICAS.')/i';

    /**
     * URL + palabra ambigua: tiene que cerrar el label o ser el label entero.
     * Cubre witwandev, mybedsdev, dev.towertravel.com.ar y secontur-t1dev,
     * sin marcar devoto.com.ar.
     */
    private const RE_URL_AMBIGUA = '/(?:'.self::AMBIGUAS.')$/i';

    /**
     * Reglas que excluyen una fila de licencia.
     *
     * @return string[] ids de las reglas que dispararon; array vacío = fila productiva
     */
    public function reglasQueExcluyen(?string $nombre, ?string $base, ?string $url): array
    {
        $reglas = [];

        if (preg_match(self::RE_NOMBRE, (string) $nombre)) {
            $reglas[] = 'nombre';
        }

        $baseNorm = strtolower(trim((string) $base));

        if (preg_match(self::RE_BASE_ESPECIFICA, $baseNorm) || preg_match(self::RE_BASE_AMBIGUA, $baseNorm)) {
            $reglas[] = 'base';
        }

        // Sólo el primer label del host: en "witwandev.towertravel.com.ar" nos
        // interesa "witwandev", no el dominio del cliente.
        $host = strtok(strtolower(trim((string) $url)), '.');

        if ($host !== false && $host !== '' &&
            (preg_match(self::RE_URL_ESPECIFICA, $host) || preg_match(self::RE_URL_AMBIGUA, $host))) {
            $reglas[] = 'url';
        }

        return $reglas;
    }

    public function esProductiva(?string $nombre, ?string $base, ?string $url): bool
    {
        return $this->reglasQueExcluyen($nombre, $base, $url) === [];
    }

    /**
     * Clave de tenant de una fila. Varias licencias pueden compartir base
     * (witwan_tower aparece en 4 filas): son dominios distintos sobre la
     * misma base de datos, o sea el mismo cliente.
     *
     * El fallback por id evita que dos filas con la base vacía se fusionen
     * en un tenant fantasma.
     */
    public function tenantKey(?string $base, int $licenciaId): string
    {
        $key = strtolower(trim((string) $base));

        return $key === '' ? 'lic:'.$licenciaId : $key;
    }

    /**
     * Descripción legible de cada regla, para el bloque de auditoría del panel.
     * El criterio de exclusión tiene que ser inspeccionable por quien lee el reporte.
     *
     * @return array<int, array{id: string, label: string, patron: string}>
     */
    public function reglas(): array
    {
        return [
            [
                'id' => 'nombre',
                'label' => 'El nombre contiene una palabra de entorno',
                'patron' => 'desarrollo, test, demo, training, staging, sandbox, dev o qa como palabra suelta',
            ],
            [
                'id' => 'base',
                'label' => 'La base de datos tiene prefijo o segmento de entorno',
                'patron' => 'la palabra al inicio de la base o después de un "_"; "dev" y "qa" además tienen que cerrar el segmento',
            ],
            [
                'id' => 'url',
                'label' => 'El subdominio contiene una palabra de entorno',
                'patron' => 'la palabra dentro del primer label del host; "dev" y "qa" sólo si lo cierran',
            ],
        ];
    }
}
