<?php

declare(strict_types=1);

namespace App\Video\Moto3D;

use Symfony\Component\Process\Process;

/** Optional local Recast fallback when the existing visibility graph cannot find a route. No service account. */
final class Moto3DNavigation
{
    public const VERSION = 'recast-navigation-0.44.0-adapter-v1';

    private static array $cache = [];

    public static function route(array $plan, array $boxes, array $from, array $to, float $radius): ?array
    {
        $floor = collect($plan['environment']['instance']['components'] ?? [])->firstWhere('type', 'floor');
        if (! is_array($floor)) { return null; }
        $request = ['floor' => $floor, 'boxes' => $boxes, 'from' => $from, 'to' => $to, 'radius' => $radius];
        $key = hash('sha256', json_encode($request));
        if (array_key_exists($key, self::$cache)) { return self::$cache[$key]; }
        // Bounded memory; whether a route exists must not depend on previous jobs in a queue worker.
        if (count(self::$cache) >= 256) { self::$cache = []; }
        self::$cache[$key] = null;
        $file = tempnam(sys_get_temp_dir(), 'm3dnav');
        if ($file === false) { return null; }
        try {
            file_put_contents($file, json_encode($request, JSON_THROW_ON_ERROR));
            $process = new Process([(string) config('video.moto3d.node_bin', 'node'), base_path('scripts/moto3d/navmesh.mjs'), $file], base_path());
            $process->setTimeout(8);
            $process->run();
            $result = json_decode(trim($process->getOutput()), true);
            if ($process->isSuccessful() && ($result['success'] ?? false) === true && count($result['path'] ?? []) >= 2) {
                self::$cache[$key] = $result['path'];
            }
        } catch (\Throwable $e) {
            // A failed fallback cannot authorize an unsafe path.
        } finally { @unlink($file); }
        return self::$cache[$key];
    }
}
