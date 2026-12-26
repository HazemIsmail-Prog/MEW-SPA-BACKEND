<?php

namespace Database\Seeders;

use App\Models\Attachment;
use Illuminate\Database\Seeder;

class AttachmentSeeder extends Seeder
{
    public function run(): void
    {
        $attachments = json_decode(file_get_contents(database_path('seeders/data/attachments.json')), true);

        $attachments = array_map(function (array $attachment): array {
            $attachment['correspondence_id'] = $attachment['document_id'];
            $attachment['upload_progress'] = 100;
            $attachment['original_name'] = pathinfo($attachment['file'], PATHINFO_FILENAME).'.pdf';
            $attachment['extension'] = 'pdf';
            $attachment['mime_type'] = 'application/pdf';
            $attachment['handoff_completed_at'] = $attachment['created_at'];
            $attachment['verified_at'] = $attachment['created_at'];
            unset($attachment['document_id']);

            return $attachment;
        }, $attachments);

        // Chunk to stay under the database parameter limit.
        foreach (array_chunk($attachments, 50) as $chunk) {
            Attachment::insert($chunk);
        }
    }
}
