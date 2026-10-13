<?php
declare(strict_types=1);

use Engine\ExportChecker;
use Engine\Exporter;
use Engine\ExportUrls;
use Engine\Renderer;

/**
 * Static exports of a site: build (Engine\Exporter) → check (Engine\ExportChecker) → ZIP →
 * history row (exports) + a version snapshot. Keeps the newest KEEP exports per site;
 * the one marked Live is never deleted automatically.
 *
 * Files: exports/{slug}/{stamp}/site/…   exports/{slug}/{stamp}/report.json   exports/{slug}/{slug}-{stamp}.zip
 */
final class ExportRepository
{
    public const KEEP = 10;

    /** Publish settings (sites.settings_json → publish) with defaults. */
    public static function settings(array $site): array
    {
        $publish = SiteRepository::settings($site)['publish'] ?? [];
        $detail = [];
        foreach (Engine\ItemPresenter::SECTION_FOR_TYPE as $type => $section) {
            $d = $publish['detail'][$type] ?? [];
            $detail[$type] = [
                'on'      => !empty($d['on']),
                'segment' => (string) ($d['segment'] ?? '') ?: (Engine\ItemTypes::instance()->get($type) ? strtolower(slugify(Engine\ItemTypes::instance()->get($type)['plural'], 40)) : $type),
            ];
        }
        $base = '/' . trim((string) ($publish['base_path'] ?? '/'), '/');
        return ['base_path' => $base === '/' ? '/' : $base . '/', 'detail' => $detail];
    }

    /** Everything the exporter needs, loaded from the database. */
    public static function data(array $site): array
    {
        $siteId = (int) $site['id'];
        $sections = [];
        $pages = PageRepository::forSite($siteId);
        foreach ($pages as $p) {
            $sections[(int) $p['id']] = SectionRepository::forPage((int) $p['id']);
        }
        $items = ItemRepository::forSite($siteId);
        $detail = Renderer::create(new ExportUrls(), 'export')->detailTypes($site);
        return [
            'site'       => $site,
            'info'       => SiteRepository::info($siteId),
            'pages'      => $pages,
            'sections'   => $sections,
            'media'      => MediaRepository::map($siteId),
            'items'      => $items,
            'categories' => ItemCategoryRepository::forSite($siteId),
            'preset'     => ThemePresetRepository::layerFor(SiteRepository::theme($site)),
            'redirects'  => RedirectRepository::resolve(RedirectRepository::forSite($siteId), $pages, $items, $detail),
        ];
    }

    /**
     * Build a static copy without recording anything (tools/render-static.php, checks).
     * @return array manifest from Exporter::build + 'report' from ExportChecker
     */
    /** Where a site's export reports demo views: only a site that is a prospect's demo has a beacon ('' = none). */
    public static function beaconFor(array $site): string
    {
        $isProspectDemo = ProspectDemo::ready() && DB::value('SELECT 1 FROM prospects WHERE site_id = ? LIMIT 1', [(int) $site['id']]);
        return $isProspectDemo ? ProspectViews::beaconUrl() : '';
    }

    public static function buildOnly(array $site, string $outDir): array
    {
        $settings = self::settings($site);
        $exporter = new Exporter(APP_ROOT, Renderer::create(new ExportUrls(), 'export')->trackDemoViews(self::beaconFor($site)));
        $data = self::data($site);
        SeoRepository::ogImages($site, $data); // share images first: pages refer to them
        $manifest = $exporter->build($data, $outDir, $settings['base_path']);
        $manifest['report'] = ExportChecker::check($outDir, $settings['base_path'], Engine\Seo::siteUrl($site));
        $manifest['data'] = $data;
        return $manifest;
    }

    /** Empty folder for throw-away builds (publish checklist): exports/{slug}/_check/. */
    public static function scratchDir(array $site): string
    {
        $dir = APP_ROOT . '/exports/' . $site['slug'] . '/_check';
        self::removeDir($dir);
        @mkdir($dir, 0775, true);
        return $dir;
    }

    /**
     * Full export: snapshot, build, check, ZIP, history row, clean-up of old exports.
     * @return array the new exports row (+ 'log')
     */
    public static function run(array $site, ?int $adminId): array
    {
        @set_time_limit(300);
        $siteId = (int) $site['id'];
        $stamp = date('Ymd-His');
        $root = 'exports/' . $site['slug'] . '/' . $stamp;
        $outDir = APP_ROOT . "/{$root}/site";
        $settings = self::settings($site);

        $versionId = VersionRepository::save($siteId, 'Export ' . date('d M Y, H:i'), $adminId);
        $exporter = new Exporter(APP_ROOT, Renderer::create(new ExportUrls(), 'export')->trackDemoViews(self::beaconFor($site)));
        try {
            $data = self::data($site);
            SeoRepository::ogImages($site, $data);
            $manifest = $exporter->build($data, $outDir, $settings['base_path']);
        } catch (Throwable $e) {
            self::removeDir(APP_ROOT . "/{$root}");
            throw $e;
        }
        $report = ExportChecker::check($outDir, $settings['base_path'], Engine\Seo::siteUrl($site));
        $checklist = PublishChecklist::evaluate($site, $data, $outDir, $report);
        $report['log'] = $manifest['log'];
        $report['checklist'] = $checklist;
        $report['pages'] = $manifest['pages'];
        file_put_contents(APP_ROOT . "/{$root}/report.json", json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $zipRel = 'exports/' . $site['slug'] . '/' . $site['slug'] . '-' . $stamp . '.zip';
        self::zip($outDir, APP_ROOT . "/{$zipRel}");

        $id = DB::insert('exports', [
            'site_id'     => $siteId,
            'version_id'  => $versionId,
            'stamp'       => $stamp,
            'folder'      => "{$root}/site",
            'zip_file'    => $zipRel,
            'zip_bytes'   => (int) filesize(APP_ROOT . "/{$zipRel}"),
            'file_count'  => $report['stats']['files'],
            'page_count'  => $report['stats']['pages'],
            'base_path'   => $settings['base_path'],
            // Checklist errors count as errors too: such an export cannot be marked LIVE.
            'status'      => $report['errors'] || $checklist['errors'] ? 'errors' : ($report['warnings'] || $checklist['warnings'] ? 'warnings' : 'ok'),
            'report_json' => json_encode(['errors' => $report['errors'], 'warnings' => $report['warnings'], 'stats' => $report['stats'], 'log' => $report['log'], 'checklist' => $checklist], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_by'  => $adminId,
        ]);
        DB::update('sites', ['published_at' => date('Y-m-d H:i:s')], ['id' => $siteId]);
        self::prune($siteId);
        return self::find($siteId, $id) + ['log' => $manifest['log']];
    }

    public static function forSite(int $siteId): array
    {
        return array_map([self::class, 'decode'], DB::all(
            'SELECT e.*, a.name AS admin_name, v.version_no FROM exports e
               LEFT JOIN admins a ON a.id = e.created_by LEFT JOIN site_versions v ON v.id = e.version_id
              WHERE e.site_id = ? ORDER BY e.created_at DESC, e.id DESC',
            [$siteId]
        ));
    }

    public static function find(int $siteId, int $id): ?array
    {
        $row = DB::one('SELECT e.*, v.version_no FROM exports e LEFT JOIN site_versions v ON v.id = e.version_id WHERE e.id = ? AND e.site_id = ?', [$id, $siteId]);
        return $row ? self::decode($row) : null;
    }

    /** Mark one export Live (pinned) — unpins any other of the site. */
    public static function setLive(int $siteId, int $id, bool $live): void
    {
        DB::transaction(function () use ($siteId, $id, $live) {
            if ($live) {
                DB::run('UPDATE exports SET is_live = 0 WHERE site_id = ?', [$siteId]);
            }
            DB::update('exports', ['is_live' => $live ? 1 : 0], ['id' => $id, 'site_id' => $siteId]);
        });
    }

    public static function delete(array $export): void
    {
        self::removeDir(APP_ROOT . '/' . dirname($export['folder']));
        @unlink(APP_ROOT . '/' . $export['zip_file']);
        DB::delete('exports', ['id' => (int) $export['id']]);
    }

    /** Keep the newest KEEP exports; the Live one is never removed. */
    public static function prune(int $siteId): int
    {
        $removed = 0;
        foreach (array_slice(self::forSite($siteId), self::KEEP) as $old) {
            if (!$old['is_live']) {
                self::delete($old);
                $removed++;
            }
        }
        return $removed;
    }

    /** Absolute path of an export's ZIP (only inside exports/). */
    public static function zipPath(array $export): ?string
    {
        $path = realpath(APP_ROOT . '/' . $export['zip_file']);
        $base = realpath(APP_ROOT . '/exports');
        return $path && $base && str_starts_with($path, $base) && is_file($path) ? $path : null;
    }

    private static function zip(string $dir, string $zipFile): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the ZIP file.');
        }
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr(str_replace('\\', '/', $f->getPathname()), strlen($dir) + 1);
            $zip->addFile($f->getPathname(), $rel); // files at the ZIP root: extract straight into the web folder
        }
        $zip->close();
    }

    private static function removeDir(string $dir): void
    {
        $real = realpath($dir);
        $base = realpath(APP_ROOT . '/exports');
        if (!$real || !$base || !str_starts_with($real, $base . DIRECTORY_SEPARATOR) || !is_dir($real)) {
            return; // only ever delete inside exports/
        }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($real);
    }

    private static function decode(array $row): array
    {
        $row['report'] = json_decode((string) ($row['report_json'] ?? ''), true) ?: ['errors' => [], 'warnings' => [], 'stats' => [], 'log' => []];
        unset($row['report_json']);
        $row['is_live'] = (bool) $row['is_live'];
        return $row;
    }
}
