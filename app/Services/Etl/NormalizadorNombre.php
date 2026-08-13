<?php

namespace App\Services\Etl;

/**
 * Normaliza nombres de ciudad y país para poder agruparlos entre bases.
 *
 * Cada tenant tiene su propio catálogo `ciudad` con ids propios, así que
 * "Buenos Aires" en 43 bases son 43 registros sin relación entre sí. La única
 * clave de agrupación disponible es el nombre, y para que sirva hay que
 * llevarlo antes a una forma canónica.
 *
 * Es una función pura y determinista a propósito: el mismo texto siempre da
 * la misma clave, sin depender de locale, de la extensión intl ni de la
 * collation de MySQL. Corre en PHP y no en SQL porque las bases de tenant son
 * utf8mb4 y witwan_brain es utf8mb3; hacerlo en SQL arrastraría mojibake a la
 * clave de agrupación.
 */
class NormalizadorNombre
{
    /**
     * Mapa de diacríticos. Explícito en vez de iconv()//TRANSLIT porque el
     * resultado de iconv depende del locale del sistema, y una clave de
     * agrupación que cambia según el servidor es una fuente de destinos
     * duplicados imposible de diagnosticar.
     */
    private const DIACRITICOS = [
        'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a', 'ã' => 'a', 'å' => 'a',
        'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
        'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o', 'õ' => 'o', 'ø' => 'o',
        'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
        'ñ' => 'n', 'ç' => 'c', 'ý' => 'y', 'ÿ' => 'y',
        'Á' => 'a', 'À' => 'a', 'Ä' => 'a', 'Â' => 'a', 'Ã' => 'a', 'Å' => 'a',
        'É' => 'e', 'È' => 'e', 'Ë' => 'e', 'Ê' => 'e',
        'Í' => 'i', 'Ì' => 'i', 'Ï' => 'i', 'Î' => 'i',
        'Ó' => 'o', 'Ò' => 'o', 'Ö' => 'o', 'Ô' => 'o', 'Õ' => 'o', 'Ø' => 'o',
        'Ú' => 'u', 'Ù' => 'u', 'Ü' => 'u', 'Û' => 'u',
        'Ñ' => 'n', 'Ç' => 'c', 'Ý' => 'y',
    ];

    /**
     * Forma canónica usada como clave de agrupación.
     */
    public function normalizar(?string $nombre): string
    {
        $texto = (string) $nombre;

        // 1. Quitar el contenido entre paréntesis: "Buenos Aires (EZE)" -> "Buenos Aires".
        //    Va primero para que el código de aeropuerto no ensucie los pasos siguientes.
        $texto = preg_replace('/\([^)]*\)/u', ' ', $texto) ?? $texto;

        // 2. Cortar el calificador que sigue a una coma o a un guión rodeado de
        //    espacios: "Cordoba, Argentina" y "Buenos Aires - Argentina".
        //    El guión sin espacios NO corta, porque partiría nombres legítimos
        //    como Winston-Salem o Baden-Baden.
        $texto = preg_split('/\s+-\s+|,/u', $texto)[0] ?? $texto;

        // 3. Sacar diacríticos, para que "Córdoba" y "Cordoba" caigan juntas.
        $texto = strtr($texto, self::DIACRITICOS);

        // 4. Mayúsculas.
        $texto = mb_strtoupper($texto, 'UTF-8');

        // 5. Todo lo que no sea letra o dígito pasa a ser separador. Cubre puntos
        //    ("S.C. de Bariloche"), comillas, barras y guiones internos sobrantes.
        $texto = preg_replace('/[^A-Z0-9]+/u', ' ', $texto) ?? $texto;

        // 6. Colapsar espacios y recortar.
        return trim(preg_replace('/\s+/u', ' ', $texto) ?? $texto);
    }

    /**
     * Clave de agrupación de un destino. El país entra en la clave porque el
     * nombre solo no alcanza: Córdoba existe en Argentina y en España, y
     * fusionarlas mezclaría las ventas de dos destinos distintos.
     */
    public function claveDestino(int $paisId, ?string $ciudad): string
    {
        return $paisId.'|'.$this->normalizar($ciudad);
    }

    /**
     * Distancia de edición entre dos nombres ya normalizados, para proponer
     * fusiones a revisión humana. Devuelve null cuando la comparación no es
     * confiable (nombres muy cortos o demasiado dispares en longitud).
     *
     * Nunca se usa para fusionar automáticamente: unir dos destinos distintos
     * deja las ventas sumadas sin rastro y es indetectable después, mientras
     * que un destino partido se ve enseguida en el ranking.
     */
    public function similitud(string $a, string $b): ?int
    {
        if ($a === '' || $b === '' || $a === $b) {
            return null;
        }

        // levenshtein() de PHP trabaja sobre bytes y corta en 255 caracteres.
        // Los nombres ya vienen normalizados a A-Z0-9, así que byte = carácter.
        if (mb_strlen($a) < 5 || mb_strlen($b) < 5) {
            return null;
        }

        if (abs(mb_strlen($a) - mb_strlen($b)) > 3) {
            return null;
        }

        return levenshtein($a, $b);
    }
}
