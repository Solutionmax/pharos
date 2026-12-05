<?php

namespace Tests\Support;

use Symfony\Component\Process\Process;

/** A logo to upload and the pictures a PDF draws, read back with poppler's pdfimages. */
trait ReadsPdfImages
{
    /** A plain PNG of the given size, made with GD. */
    protected function logoPng(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 18, 120, 110));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** @return list<array{page: int, width: int, height: int}> every picture drawn, page by page */
    protected function pdfImages(string $pdf): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pharos-pdf-images-');
        try {
            file_put_contents($path, $pdf);
            $list = new Process(['pdfimages', '-list', $path]);
            $list->mustRun();
            $images = [];
            // Two header lines, then: page num type width height ...
            foreach (array_slice(explode("\n", trim($list->getOutput())), 2) as $line) {
                $cells = preg_split('/\s+/', trim($line)) ?: [];
                if (($cells[2] ?? null) === 'image') {
                    $images[] = ['page' => (int) $cells[0], 'width' => (int) $cells[3], 'height' => (int) $cells[4]];
                }
            }

            return $images;
        } finally {
            unlink($path);
        }
    }
}
