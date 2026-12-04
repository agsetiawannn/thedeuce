<?php

namespace App\Http\Controllers;

use App\Models\EventPhoto;
use App\Models\Event;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class EventPhotoController extends Controller
{
    private function isAdmin($user)
    {
        if (!$user || !$user->email) return false;
        $allowed = [
            'anandazhou09@gmail.com',
            'idabagusadhya@gmail.com',
            'abiseka33@gmail.com',
            'setiawan18221@gmail.com',
            'adiinugrahaa99@gmail.com'
        ];
        return in_array(strtolower($user->email), $allowed);
    }

    public function upload(Request $request, $eventId)
    {
        if (!$this->isAdmin($request->user())) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Unauthorized. Anda tidak memiliki akses admin untuk upload foto.'], 403);
            }
            return back()->with('error', 'Unauthorized.');
        }

        $request->validate([
            'photos' => 'required|array|min:1|max:20',
            'photos.*' => 'required|file|mimes:jpeg,jpg,png,gif,webp,bmp,heic,heif,avif|max:51200', // Up to 50MB per photo
        ], [
            'photos.*.mimes' => 'Format foto tidak didukung. Gunakan JPG, PNG, WEBP, GIF, atau HEIC/HEIF.',
            'photos.*.max' => 'Ukuran 1 foto maksimal 50MB.',
        ]);

        $event = Event::findOrFail($eventId);
        $uploaded = [];

        foreach ($request->file('photos') as $photo) {
            if (!$photo->isValid()) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'File upload gagal diterima server: ' . $photo->getErrorMessage()], 422);
                }
                return back()->with('error', 'File upload gagal: ' . $photo->getErrorMessage());
            }

            $origExt = strtolower($photo->getClientOriginalExtension() ?: $photo->extension() ?: 'jpg');
            $baseName = time() . '_' . uniqid();

            // Convert HEIC/HEIF/AVIF to high-quality JPEG so all browsers & canvas can display it,
            // while keeping JPEG/PNG/WEBP 100% raw & uncompressed.
            if (in_array($origExt, ['heic', 'heif', 'avif']) && extension_loaded('imagick') && class_exists('Imagick')) {
                try {
                    $imagickClass = 'Imagick';
                    /** @var object $imagick */
                    $imagick = new $imagickClass($photo->getRealPath());
                    if (method_exists($imagick, 'autoOrient')) {
                        $imagick->autoOrient();
                    }
                    $imagick->setImageFormat('jpeg');
                    if (defined('Imagick::COMPRESSION_JPEG')) {
                        $imagick->setImageCompression(constant('Imagick::COMPRESSION_JPEG'));
                    }
                    $imagick->setImageCompressionQuality(100);

                    $filename = $baseName . '.jpg';
                    $relativePath = 'event_photos/' . $eventId . '/' . $filename;
                    Storage::disk('public')->makeDirectory('event_photos/' . $eventId);
                    $imagick->writeImage(Storage::disk('public')->path($relativePath));
                    $imagick->clear();
                    $imagick->destroy();
                    $path = $relativePath;
                } catch (\Throwable $e) {
                    $filename = $baseName . '.' . $origExt;
                    $path = $photo->storeAs('event_photos/' . $eventId, $filename, 'public');
                }
            } else {
                $filename = $baseName . '.' . $origExt;
                $path = $photo->storeAs('event_photos/' . $eventId, $filename, 'public');
            }

            $record = EventPhoto::create([
                'event_id' => $eventId,
                'filename' => $photo->getClientOriginalName(),
                'path' => $path,
                'uploaded_by' => $request->user()->email,
            ]);

            $uploaded[] = [
                'id' => $record->id,
                'filename' => $record->filename,
                'url' => '/storage/' . $record->path,
            ];
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => count($uploaded) . ' photo(s) uploaded.',
                'photos' => $uploaded,
            ]);
        }

        return back()->with('success', count($uploaded) . ' photo(s) uploaded.');
    }

    public function destroy(Request $request, $eventId, $photoId)
    {
        $photo = EventPhoto::where('event_id', $eventId)->findOrFail($photoId);

        $user = $request->user();
        $canDelete = $this->isAdmin($user) || ($user && strtolower($user->email) === strtolower($photo->uploaded_by));

        if (!$canDelete) {
            return back()->with('error', 'Unauthorized.');
        }

        Storage::disk('public')->delete($photo->path);
        $photo->delete();

        return back()->with('success', 'Photo deleted.');
    }
}
