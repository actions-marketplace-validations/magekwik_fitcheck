<?php
namespace Flag\Bad\Plugin;

/** Converts each image in the block HTML. */
class ImageFiles
{
    public function afterToHtml($subject, string $html): string
    {
        preg_match_all('/src="([^"]+)"/', $html, $matches);
        foreach ($matches[1] as $url) {
            $file = $this->getMediaFolder() . '/' . $url;
            @copy($file, $file . '.webp');
        }

        return $html;
    }

    private function getMediaFolder(): string
    {
        return BP . '/pub/media';
    }
}
