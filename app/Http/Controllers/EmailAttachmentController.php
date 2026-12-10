<?php

namespace App\Http\Controllers;

use App\Models\MailMessage;
use App\Models\Proposal;
use App\Services\Gmail;
use Illuminate\Support\Facades\DB;
use Throwable;
use ZBateson\MailMimeParser\MailMimeParser;

class EmailAttachmentController extends Controller
{
    public function intake(string $source, int $attachment)
    {
        $record = DB::table('intake_sources')->where('id', $source)->first();
        abort_unless($record && $attachment >= 0, 404);
        $metadata = json_decode($record->attachments ?? '[]', true)[$attachment] ?? null;
        abort_unless($metadata, 404);
        if (! $record->raw_email) {
            $message = MailMessage::findOrFail($metadata['mail_message_id'] ?? Proposal::where('intake_source_id', $source)->whereNotNull('mail_message_id')->value('mail_message_id'));

            return $this($message, $metadata['id'], app(Gmail::class));
        }
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $record->raw_email);
        rewind($stream);
        $message = (new MailMimeParser)->parse($stream, false);
        $part = array_values($message->getAllAttachmentParts())[$attachment] ?? null;
        abort_unless($part, 404);
        $content = $part->getBinaryContentStream()?->getContents() ?? '';
        $filename = preg_replace('/[^\pL\pN._-]/u', '_', $metadata['name']);

        return response($content)->header('Content-Type', 'application/octet-stream')->header('Content-Disposition', 'attachment; filename="'.$filename.'"')->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, max-age=300');
    }

    public function __invoke(MailMessage $message, string $attachment, Gmail $gmail)
    {
        $metadata = collect($message->attachments)->firstWhere('id', $attachment);
        abort_unless($metadata, 404);
        try {
            $id = str_starts_with($message->remote_id, 'sent:') ? substr($message->remote_id, 5) : $message->remote_id;
            $file = $gmail->service()->users_messages_attachments->get('me', $id, $attachment);
            $content = base64_decode(strtr($file->getData(), '-_', '+/'), true);
            abort_if($content === false, 502);
            $filename = preg_replace('/[^\pL\pN._-]/u', '_', $metadata['name']);
            $inline = in_array($metadata['mime'] ?? '', ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'], true);

            return response($content)->header('Content-Type', $inline ? $metadata['mime'] : 'application/octet-stream')->header('Content-Disposition', ($inline ? 'inline' : 'attachment').'; filename="'.$filename.'"')->header('X-Content-Type-Options', 'nosniff')->header('Cache-Control', 'private, max-age=300');
        } catch (Throwable) {
            return back()->with('integration_error', 'Attachment download failed. Reconnect Gmail and retry; cached evidence was retained.');
        }
    }
}
