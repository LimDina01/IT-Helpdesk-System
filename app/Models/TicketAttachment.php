<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;

class TicketAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'ticket_id',
        'message_id',
        'uploaded_by_id',
        'original_filename',
        'storage_path',
        'mime_type',
        'file_size_bytes',
    ];

    protected $casts = [
        'file_size_bytes' => 'integer',
    ];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(TicketMessage::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_id');
    }

    public function getFormattedSizeAttribute(): string
    {
        $bytes = $this->file_size_bytes;
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2).' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2).' KB';
        }

        return $bytes.' B';
    }

    /**
     * Determine whether this attachment is an audio/voice recording.
     */
    public function isAudio(): bool
    {
        $mime = strtolower((string) $this->mime_type);
        if (str_starts_with($mime, 'audio/')) {
            return true;
        }

        $ext = strtolower(pathinfo((string) $this->original_filename, PATHINFO_EXTENSION));
        if (in_array($ext, ['weba', 'ogg', 'oga', 'm4a', 'mp3', 'wav', 'aac'], true)) {
            return true;
        }

        return $ext === 'webm' && str_starts_with(strtolower((string) $this->original_filename), 'voice_');
    }

    /**
     * Normalize MIME type for uploaded files (notably WebM/MP4 voice recordings detected as video/* by finfo).
     */
    public static function resolveMimeType(UploadedFile $file): string
    {
        $detected = strtolower((string) ($file->getMimeType() ?? 'application/octet-stream'));
        $client = strtolower((string) $file->getClientMimeType());
        $name = strtolower((string) $file->getClientOriginalName());

        if (str_starts_with($detected, 'audio/')) {
            return $detected;
        }

        if (str_starts_with($client, 'audio/')) {
            return explode(';', $client)[0];
        }

        if (str_starts_with($name, 'voice_') && str_ends_with($name, '.webm')) {
            return 'audio/webm';
        }

        if (str_starts_with($name, 'voice_') && (str_ends_with($name, '.m4a') || str_ends_with($name, '.mp4'))) {
            return 'audio/mp4';
        }

        return $detected;
    }
}
