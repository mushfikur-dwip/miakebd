/**
 * Review photos are redrawn in the browser before they are sent, for two
 * reasons:
 * - size: the server takes at most 2 MB a photo, and a phone camera's JPEG is
 *   3-6 MB. Sent as it is, it fails the whole review (star included), and
 *   the review link in the reminder SMS is opened on a phone;
 * - privacy: review photos are published, and a phone's JPEG usually carries
 *   EXIF metadata, often with the GPS position it was taken at (the
 *   customer's home). Drawing the picture on a canvas and encoding it again
 *   keeps the pixels and drops all of that metadata.
 *
 * So every JPEG and WebP, and anything else that is not a PNG, is redrawn
 * with its longer side at most MAX_SIDE and encoded as a JPEG, at lower
 * qualities until it fits. Only a PNG within the limit is sent untouched:
 * PNGs (screenshots, graphics) rarely carry a location.
 */

export const MAX_BYTES = 2048 * 1024;

export const MAX_SIDE = 1600;

const QUALITIES = [0.85, 0.7, 0.55];

/** The size to draw at: the longer side at most maxSide, same ratio. */
export function targetSize(width, height, maxSide = MAX_SIDE) {
    const longer = Math.max(width, height);

    if (longer <= maxSide) {
        return { width, height };
    }

    return {
        width: Math.round((width * maxSide) / longer),
        height: Math.round((height * maxSide) / longer),
    };
}

/**
 * Throws when the browser cannot read the file as an image. An <img> is the
 * fallback because some browsers lack createImageBitmap, or refuse a format
 * their <img> can show.
 */
async function decode(file) {
    if (typeof createImageBitmap === 'function') {
        try {
            const bitmap = await createImageBitmap(file);

            return { source: bitmap, width: bitmap.width, height: bitmap.height, release: () => bitmap.close() };
        } catch (e) {
            // Tried again as an <img> below.
        }
    }

    const url = URL.createObjectURL(file);

    try {
        const image = await new Promise((resolve, reject) => {
            const img = new Image();
            img.onload = () => resolve(img);
            img.onerror = () => reject(new Error('The photo could not be read.'));
            img.src = url;
        });

        return { source: image, width: image.naturalWidth, height: image.naturalHeight, release: () => {} };
    } finally {
        URL.revokeObjectURL(url);
    }
}

function jpeg(canvas, quality) {
    return new Promise((resolve) => canvas.toBlob(resolve, 'image/jpeg', quality));
}

/**
 * The file to send: a PNG within MAX_BYTES as it is, anything else as a
 * metadata-free JPEG copy within MAX_BYTES.
 */
export async function fitPhoto(file) {
    if (file.type === 'image/png' && file.size <= MAX_BYTES) {
        return file;
    }

    const image = await decode(file);

    try {
        const { width, height } = targetSize(image.width, image.height);
        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;

        const context = canvas.getContext('2d');
        // JPEG has no transparency; a transparent PNG would come out black.
        context.fillStyle = '#ffffff';
        context.fillRect(0, 0, width, height);
        context.drawImage(image.source, 0, 0, width, height);

        for (const quality of QUALITIES) {
            const blob = await jpeg(canvas, quality);

            if (blob && blob.size <= MAX_BYTES) {
                const name = String(file.name || '').replace(/\.[^.]*$/, '') || 'photo';

                return new File([blob], name + '.jpg', { type: 'image/jpeg' });
            }
        }
    } finally {
        image.release();
    }

    throw new Error('The photo could not be made small enough.');
}
