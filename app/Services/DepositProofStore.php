<?php

namespace App\Services;

use App\Models\AgentOrder;
use App\Models\DepositProof;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Turns an uploaded payment slip into a stored, safe image.
 *
 * Every upload is decoded and re-encoded as a JPEG no wider or taller than
 * 1600 px: that strips location and device metadata, neutralises anything
 * hidden in the file, and keeps a phone screenshot around 150 KB while the
 * amount, reference and time on it stay readable.
 *
 * Three steps, so a caller can refuse a bad file BEFORE it creates an order:
 * encode() proves the file is a picture, fingerprint() identifies the file
 * (a slip may back one deposit only), and persist() writes it.
 */
final class DepositProofStore
{
    private const MAX_SIDE = 1600;
    private const QUALITY = 80;

    /**
     * Decode and re-encode. Throws a message fit to show the player when the
     * bytes are not a picture.
     *
     * @return array{jpeg: string, width: int, height: int}
     */
    public function encode(string $raw): array
    {
        if (! extension_loaded('gd') || ! function_exists('imagecreatefromstring')) {
            throw new InvalidArgumentException('Screenshots cannot be processed on this server right now.');
        }

        $image = $raw !== '' ? @imagecreatefromstring($raw) : false;
        if (! $image) {
            throw new InvalidArgumentException('That file is not a picture we can read. Upload a JPG or PNG screenshot.');
        }

        try {
            [$width, $height] = [imagesx($image), imagesy($image)];
            $scale = min(1, self::MAX_SIDE / max($width, $height));
            $w = max(1, (int) round($width * $scale));
            $h = max(1, (int) round($height * $scale));

            // Onto a white canvas: a PNG screenshot with transparency would turn black as a JPEG.
            $canvas = imagecreatetruecolor($w, $h);
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
            imagecopyresampled($canvas, $image, 0, 0, 0, 0, $w, $h, $width, $height);

            ob_start();
            $ok = imagejpeg($canvas, null, self::QUALITY);
            $jpeg = (string) ob_get_clean();
            imagedestroy($canvas);
        } finally {
            imagedestroy($image);
        }

        if (! $ok || $jpeg === '') {
            throw new InvalidArgumentException('The screenshot could not be saved. Try again with a JPG or PNG.');
        }

        return ['jpeg' => $jpeg, 'width' => $w, 'height' => $h];
    }

    /** Identifies the file the player sent, so one slip cannot back two deposits. */
    public static function fingerprint(string $raw): string
    {
        return hash('sha256', $raw);
    }

    /**
     * Write an encoded slip against an order. Call DepositProof::ensureTable()
     * BEFORE opening a transaction: creating the table inside one would commit it.
     *
     * @param  array{jpeg: string, width: int, height: int}  $encoded
     */
    public function persist(AgentOrder $order, array $encoded, string $fingerprint): DepositProof
    {
        $values = [
            'user_id' => $order->user_id,
            'mime' => 'image/jpeg',
            'bytes' => strlen($encoded['jpeg']),
            'width' => $encoded['width'],
            'height' => $encoded['height'],
            'data' => base64_encode($encoded['jpeg']),
        ];

        if (DepositProof::hasFingerprintColumn()) {
            $values['content_hash'] = $fingerprint;
        }

        return DepositProof::query()->updateOrCreate(['agent_order_id' => $order->id], $values);
    }

    public function store(AgentOrder $order, UploadedFile $file): DepositProof
    {
        return $this->storeRaw($order, (string) file_get_contents($file->getRealPath()));
    }

    /** Encode and persist in one go (an after-the-fact upload, or a photo from the bot). */
    public function storeRaw(AgentOrder $order, string $raw): DepositProof
    {
        $encoded = $this->encode($raw);
        DepositProof::ensureTable();

        return $this->persist($order, $encoded, self::fingerprint($raw));
    }
}
