<?php
declare(strict_types=1);

/**
 * Calculs purs sur le graphe de tâches. $deps : [code => [codes des prérequis]].
 * Même logique que tree.js côté navigateur.
 */
final class Graph
{
    /** Renvoie le cycle trouvé (ex. ['A','B','A']) ou null si le graphe est acyclique. */
    public static function findCycle(array $deps): ?array
    {
        $color = [];   // 0 = non vu, 1 = sur la pile, 2 = terminé
        $stack = [];
        $visit = function (string $n) use (&$visit, &$color, &$stack, $deps): ?array {
            $color[$n] = 1;
            $stack[] = $n;
            foreach ($deps[$n] ?? [] as $d) {
                $c = $color[$d] ?? 0;
                if ($c === 1) {
                    $cycle = array_slice($stack, array_search($d, $stack, true));
                    $cycle[] = $d;
                    return $cycle;
                }
                if ($c === 0 && ($r = $visit((string)$d))) return $r;
            }
            array_pop($stack);
            $color[$n] = 2;
            return null;
        };
        foreach (array_keys($deps) as $n) {
            if (($color[$n] ?? 0) === 0 && ($r = $visit((string)$n))) return $r;
        }
        return null;
    }

    /** Niveau = plus long chemin depuis une tâche sans prérequis (graphe supposé acyclique). */
    public static function levels(array $deps): array
    {
        $lvl = [];
        $get = function (string $n) use (&$get, &$lvl, $deps): int {
            if (isset($lvl[$n])) return $lvl[$n];
            $l = 0;
            foreach ($deps[$n] ?? [] as $d) $l = max($l, $get((string)$d) + 1);
            return $lvl[$n] = $l;
        };
        foreach (array_keys($deps) as $n) $get((string)$n);
        return $lvl;
    }

    /** État : done (vert), can (bleu, faisable), todo (noir, bloquée). */
    public static function states(array $deps, array $done): array
    {
        $out = [];
        foreach ($deps as $n => $ds) {
            $out[$n] = !empty($done[$n]) ? 'done'
                : (self::allDone($ds, $done) ? 'can' : 'todo');
        }
        return $out;
    }

    public static function allDone(array $codes, array $done): bool
    {
        foreach ($codes as $d) if (empty($done[$d])) return false;
        return true;
    }

    /** Tâches qui dépendent directement de chaque tâche. */
    public static function reverse(array $deps): array
    {
        $r = array_fill_keys(array_keys($deps), []);
        foreach ($deps as $n => $ds) foreach ($ds as $d) $r[$d][] = (string)$n;
        return $r;
    }
}
