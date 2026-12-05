<?php

namespace App\Http\Controllers\PublicFeatures;

use App\Http\Controllers\Controller;
use App\Services\Branding;
use App\Services\MonthlyUptimeReport;
use App\Services\PageContext;
use App\Services\PublicComponents;
use App\Support\Csv;
use Carbon\CarbonImmutable;
use Closure;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ReportController extends Controller
{
    /** A finished month no longer moves; a day bounds what a late import or edit leaves stale. */
    public const FINISHED_MONTH_SECONDS = 86400;

    /** The month under way changes with every check, so its file is kept briefly. */
    public const CURRENT_MONTH_SECONDS = 600;

    /** The left and right page margin of the PDF in points, as in its @page rule. */
    private const PDF_MARGIN = 40;

    public function show(Request $request, MonthlyUptimeReport $reports)
    {
        $admin = $request->is('admin/*');
        // Switched off, the reports are gone for visitors, downloads included: a
        // hidden link alone would leave every address answering.
        abort_if(! $admin && ! app(Branding::class)->module('page.show_reports'), 404);
        $month = $reports->month($request);
        $format = str_ends_with($request->path(), '.csv') ? 'csv' : (str_ends_with($request->path(), '.pdf') ? 'pdf' : 'html');
        if ($format === 'html') {
            $report = $reports->build($month, ! $admin);
            if ($admin) {
                // The name of a service links to its edit screen only for someone who may open it.
                $canEdit = $request->user()->canEditPage(app(PageContext::class)->page()->id);

                return view('admin.reports', ['report' => $report, 'notes' => $reports->adminNotes($report), 'canEdit' => $canEdit]);
            }

            // Visitors get uptime, downtime and incidents; the seconds stay in the CSV.
            return view('public.report', ['report' => $report, 'notes' => $reports->visitorNotes($report)]);
        }

        $render = function () use ($format, $month, $admin, $reports): string {
            $report = $reports->build($month, ! $admin);

            // The PDF has the admin's figures; a visitor's copy counts only the public incidents.
            return $format === 'csv' ? $this->csv($report) : $this->pdf($report, $reports->adminNotes($report, publicIncidents: ! $admin));
        };
        // A public PDF costs seconds of CPU; anyone can ask for it, so it is made
        // once per month, page, language and set of visible services. The admin
        // copy shows every service and is rendered fresh.
        $body = $admin ? $render() : $this->remember($format, $month, $render);
        $type = $format === 'csv' ? 'text/csv; charset=UTF-8' : 'application/pdf';

        return response($body)->header('Content-Type', $type)
            ->header('Content-Disposition', 'attachment; filename="uptime-'.$month.'.'.$format.'"')
            ->header('Cache-Control', 'no-store');
    }

    /** @param  Closure(): string  $render */
    private function remember(string $format, string $month, Closure $render): string
    {
        $page = app(PageContext::class)->page();
        $visible = PublicComponents::query()->orderBy('position')->orderBy('id')->limit(501)->get(['id', 'name'])
            ->map(fn ($component) => [$component->id, $component->name])->all();
        // What the file shows besides the numbers: the services, the page name,
        // the accent colour, the release that drew it and, with the Brand pack,
        // the logo (by its content, so a new picture under the same name counts).
        $branding = app(Branding::class);
        $logo = $branding->logoPath();
        $fingerprint = hash('sha256', (string) json_encode([$visible, $page->name, $branding->accent(), config('pharos.version'),
            $branding->licensed(), $logo, $logo === null ? null : hash_file('xxh128', $logo)]));
        $key = implode(':', ['pharos', 'report', $page->id, $month, app()->getLocale(), $format, $fingerprint]);
        $seconds = $month === now('UTC')->format('Y-m') ? self::CURRENT_MONTH_SECONDS : self::FINISHED_MONTH_SECONDS;

        // Base64: a database cache on MySQL stores text, and a PDF is binary.
        return (string) base64_decode((string) Cache::remember($key, $seconds, fn () => base64_encode($render())), true);
    }

    private function csv(array $report): string
    {
        $stream = fopen('php://temp', 'r+');
        fputcsv($stream, ['Service', 'Up seconds', 'Down seconds', 'Uptime %', 'Coverage %', 'Excluded maintenance seconds', 'Unobserved seconds', 'Month', 'Timezone', 'Accounting notes'], ',', '"', '');
        foreach ($report['rows'] as $row) {
            fputcsv($stream, array_map(Csv::cell(...), [$row['name'], $row['up_seconds'], $row['down_seconds'], $row['uptime'] === null ? '' : number_format($row['uptime'], 2, '.', ''), $row['coverage'], $row['excluded_seconds'], $row['unobserved_seconds'], $report['month'], 'UTC', __('Historical daily totals may include maintenance observations. They are preserved and are not reconstructed.')]), ',', '"', '');
        }
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    private function pdf(array $report, array $notes): string
    {
        // The fonts, Dompdf's own files and the public disk, where an uploaded logo lives; nothing else.
        $chroot = [storage_path('app'), public_path('fonts'), Storage::disk('public')->path('')];
        $options = new Options(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false, 'defaultFont' => 'DejaVu Sans', 'chroot' => $chroot, 'tempDir' => storage_path('app'), 'fontDir' => storage_path('app'), 'fontCache' => storage_path('app')]);
        $pdf = new Dompdf($options);
        $pageName = app(PageContext::class)->page()->name;
        $period = CarbonImmutable::createFromFormat('!Y-m', $report['month'], 'UTC')->translatedFormat('F Y');
        $logo = $this->logo();
        $pdf->loadHtml(view('public.report-pdf', compact('report', 'notes', 'pageName', 'period', 'logo'))->render());
        $pdf->setPaper('A4', 'landscape');
        $pdf->render();
        $this->footer($pdf, Str::limit($pageName, 80).' · '.__('Monthly uptime report').' · '.$period);

        return (string) $pdf->output();
    }

    /** Under every page: what the file is on the left, the page count on the right margin. */
    private function footer(Dompdf $pdf, string $text): void
    {
        $canvas = $pdf->getCanvas();
        $sans = $pdf->getFontMetrics()->getFont('Plus Jakarta Sans', 'normal');
        $mono = $pdf->getFontMetrics()->getFont('JetBrains Mono', 'normal');
        $grey = [0.40, 0.44, 0.52];
        $y = $canvas->get_height() - 30;
        $canvas->page_text(self::PDF_MARGIN, $y, $text, $sans, 7.5, $grey);
        // Measured per page, so "12 / 12" ends on the margin where "1 / 2" does.
        $canvas->page_script(function (int $page, int $pages, Canvas $canvas, FontMetrics $metrics) use ($mono, $grey, $y) {
            $count = $page.' / '.$pages;
            $canvas->text($canvas->get_width() - self::PDF_MARGIN - $metrics->getTextWidth($count, $mono, 7), $y, $count, $mono, 7, $grey);
        });
    }

    /**
     * The Brand pack logo, when Dompdf can draw it on this server. PNG and WebP
     * go through GD, which not every PHP has (the Docker image does not); JPEG
     * does not need it. Without it, or for a file that is no picture, the page
     * name heads the PDF instead.
     */
    private function logo(): ?string
    {
        $path = app(Branding::class)->logoPath();
        // A broken upload is no reason to refuse the report: it falls back to the name.
        $size = $path === null ? false : @getimagesize($path);

        return match ($size === false ? null : $size[2]) {
            IMAGETYPE_JPEG => $path,
            IMAGETYPE_PNG => function_exists('imagecreatefrompng') ? $path : null,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? $path : null,
            default => null,
        };
    }
}
