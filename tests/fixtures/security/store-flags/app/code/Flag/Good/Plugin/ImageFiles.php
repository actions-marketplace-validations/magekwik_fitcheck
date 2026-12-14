<?php
namespace Flag\Good\Plugin;

/** Converts each image in the block HTML, after checking the file is inside pub/media. */
class ImageFiles
{
    public function afterToHtml($subject, string $html): string
    {
        preg_match_all('/src="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $url) {
            $file = $this->getMediaFolder() . '/' . $url;
        $real = realpath($file);
        if ($real === false || !str_starts_with($real, $this->getMediaFolder() . '/')) {
            return $html;
        }
            @copy($file, $file . '.webp');
        }

        return $html;
    }

    private function getMediaFolder(): string
    {
        return BP . '/pub/media';
    }
}
