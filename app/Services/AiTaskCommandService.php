<?php
namespace App\Services;

/** Command Center submissions awaiting a future AI Task Orchestrator. */
final class AiTaskCommandService
{
    private const MAX_INSTRUCTION = 3000;
    private const MAX_AUDIO = 10 * 1024 * 1024;
    private const AUDIO_MIME = [
        'audio/webm' => 'webm', 'video/webm' => 'webm', 'audio/ogg' => 'ogg',
        'audio/mp4' => 'm4a', 'audio/mpeg' => 'mp3', 'audio/wav' => 'wav',
        'audio/x-wav' => 'wav', 'audio/aac' => 'aac', 'application/octet-stream' => 'webm',
    ];

    public static function ready(): bool
    {
        try { db()->query('SELECT instruction, input_type, audio_path, status FROM ai_task_commands LIMIT 1'); return true; }
        catch (\Throwable) { return false; }
    }

    /** @return array{id:int,status:string,input_type:string,created_at:string} */
    public static function submit(string $instruction, int $userId): array
    {
        $instruction = redact_secrets(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $instruction)));
        if (mb_strlen($instruction) > self::MAX_INSTRUCTION) throw new \InvalidArgumentException('The instruction is too long (max 3000 characters).');
        $file = $_FILES['audio'] ?? null;
        $audio = $file && is_array($file) && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
        if ($instruction === '' && !$audio) throw new \InvalidArgumentException('Write an instruction or record a voice task.');
        $audioPath = null;
        if ($audio) $audioPath = self::storeAudio($file);

        $type = $instruction !== '' && $audio ? 'mixed' : ($audio ? 'voice' : 'text');
        try {
            $pdo = db();
            $st = $pdo->prepare('INSERT INTO ai_task_commands (user_id,instruction,input_type,audio_path,status,created_at) VALUES (?,?,?,?,?,NOW())');
            $st->execute([$userId ?: null, $instruction, $type, $audioPath, 'queued']);
            $id = (int)$pdo->lastInsertId();
            $st = $pdo->prepare('SELECT created_at FROM ai_task_commands WHERE id=?'); $st->execute([$id]);
            $created = (string)$st->fetchColumn();
            AuditService::log('ai.command_submit', 'ai_command', $id, $type . ' instruction queued');
            return ['id' => $id, 'status' => 'queued', 'input_type' => $type, 'created_at' => $created];
        } catch (\Throwable $e) {
            if ($audioPath) self::deleteAudio($audioPath);
            throw $e;
        }
    }

    /** @return array<int,array{id:int,instruction:string,input_type:string,status:string,created_at:string}> */
    public static function recent(int $userId, int $limit = 8): array
    {
        $st = db()->prepare('SELECT id,instruction,input_type,status,created_at FROM ai_task_commands WHERE user_id=? ORDER BY id DESC LIMIT ' . max(1, min(25, $limit)));
        $st->execute([$userId]);
        return $st->fetchAll();
    }

    private static function storeAudio(array $file): string
    {
        $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) throw new \InvalidArgumentException('The recording is larger than the server upload limit.');
        if ($err !== UPLOAD_ERR_OK) throw new \InvalidArgumentException('The recording could not be uploaded.');
        $tmp = (string)($file['tmp_name'] ?? '');
        if ($tmp === '' || !is_uploaded_file($tmp)) throw new \InvalidArgumentException('The recording upload is invalid.');
        $size = (int)($file['size'] ?? filesize($tmp));
        if ($size < 1) throw new \InvalidArgumentException('The recording is empty.');
        if ($size > self::MAX_AUDIO) throw new \InvalidArgumentException('The recording is too large (max 10 MB).');
        $mime = strtolower(trim(explode(';', (string)($file['type'] ?? ''))[0]));
        if (!isset(self::AUDIO_MIME[$mime])) throw new \InvalidArgumentException('Unsupported recording format.');

        $root = __DIR__ . '/../../storage/ai_commands';
        if (!is_dir($root) && !mkdir($root, 0775, true) && !is_dir($root)) throw new \RuntimeException('Could not create the command recording directory.');
        $dir = $root . '/' . date('Ym');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) throw new \RuntimeException('Could not create the command recording directory.');
        $name = bin2hex(random_bytes(16)) . '.' . self::AUDIO_MIME[$mime];
        $path = date('Ym') . '/' . $name;
        if (!copy($tmp, $dir . '/' . $name)) throw new \RuntimeException('Could not store the command recording.');
        return $path;
    }

    private static function deleteAudio(string $path): void
    {
        $base = realpath(__DIR__ . '/../../storage/ai_commands');
        $target = realpath(__DIR__ . '/../../storage/ai_commands/' . $path);
        if ($base && $target && str_starts_with($target, $base . DIRECTORY_SEPARATOR)) @unlink($target);
    }
}
