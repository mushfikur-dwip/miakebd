<?php

namespace App\Support;

use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Stores every upload under a name whose extension is what its bytes are.
 *
 * The media library keeps the client's file name, and public/storage is
 * served straight from disk. A real PNG called photo.html passes image|mimes
 * (they sniff the content) and was then served as a page on this origin -
 * from any staff account that can upload a picture, with the owner's session
 * one link away. The media library itself only refuses server-side
 * extensions such as .php.
 *
 * The rest of the client's name stays (product image names help image
 * search), its inner dots made dashes so nothing reads as a second
 * extension. A name the code chooses - usingFileName(), or a file added by
 * its path such as a barcode - is left alone; customer photos get random
 * names from CustomerPhoto.
 */
class SafeFileAdder extends FileAdder
{
    public function setFile($file): self
    {
        parent::setFile($file);

        if ($file instanceof UploadedFile) {
            $base = str_replace('.', '-', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));

            $this->setFileName(($base === '' ? 'file' : $base) . '.' . ($file->guessExtension() ?: 'bin'));
        }

        return $this;
    }
}
