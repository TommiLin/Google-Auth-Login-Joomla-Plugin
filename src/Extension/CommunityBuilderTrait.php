<?php
namespace Joomla\Plugin\System\Googleauth\Extension;

defined('_JEXEC') or die;

trait CommunityBuilderTrait
{
    private function isCommunityBuilderAvailable(): bool
    {
        if ($this->cbAvailable !== null) {
            return $this->cbAvailable;
        }

        $db = $this->getDatabase();
        $cbTable = $db->getPrefix() . 'comprofiler';

        return $this->cbAvailable = in_array($cbTable, $db->getTableList(), true);
    }

    private function syncCommunityBuilderUser(int $userId, string $avatarUrl = ''): void
    {
        if (!$this->isCommunityBuilderAvailable()) {
            return;
        }

        $db = $this->getDatabase();

        $joomlaUser = $this->loadUser($userId);
        $nameParts = explode(' ', trim($joomlaUser->name), 2);
        $firstName = $nameParts[0] ?? $joomlaUser->username;
        $lastName = $nameParts[1] ?? '';

        // Check whether the Community Builder profile already exists.
        $query = $db->getQuery(true)
            ->select($db->quoteName('id') . ', ' . $db->quoteName('avatar'))
            ->from($db->quoteName('#__comprofiler'))
            ->where($db->quoteName('id') . ' = ' . (int) $userId);

        $db->setQuery($query);
        $cbUser = $db->loadObject();
        $exists = $cbUser !== null;

        $avatarFileName = '';

        // Existing profile data is authoritative; only an empty avatar may be filled.
        if ($avatarUrl !== '' && (!$exists || (string) $cbUser->avatar === '')) {
            $avatarFileName = $this->downloadCommunityBuilderAvatar($userId, $avatarUrl);
        }

        if ($exists) {
            if ($avatarFileName === '') {
                return;
            }
            // A concurrent profile edit must not lose its newly uploaded avatar.
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__comprofiler'))
                ->set($db->quoteName('avatar') . ' = ' . $db->quote($avatarFileName))
                ->set($db->quoteName('avatarapproved') . ' = 1')
                ->where($db->quoteName('id') . ' = ' . (int) $userId)
                ->where('(' . $db->quoteName('avatar') . ' IS NULL OR ' . $db->quoteName('avatar') . ' = ' . $db->quote('') . ')');
        } else {
            $columns = [
                $db->quoteName('id'),
                $db->quoteName('user_id'),
                $db->quoteName('confirmed'),
                $db->quoteName('approved'),
                $db->quoteName('firstname'),
                $db->quoteName('lastname')
            ];

            $values = [
                (int) $userId,
                (int) $userId,
                1,
                1,
                $db->quote($firstName),
                $db->quote($lastName)
            ];

            if ($avatarFileName !== '') {
                $columns[] = $db->quoteName('avatar');
                $columns[] = $db->quoteName('avatarapproved');
                $values[] = $db->quote($avatarFileName);
                $values[] = 1;
            }

            $query = $db->getQuery(true)
                ->insert($db->quoteName('#__comprofiler'))
                ->columns($columns)
                ->values(implode(', ', $values));
        }

        $db->setQuery($query);
        $db->execute();
    }

    /** Downloads bounded image bytes over HTTPS from allowlisted Google avatar hosts. */
    private function fetchAvatarBytes(string $avatarUrl): string
    {
        // No automatic redirects: every destination must pass the same HTTPS allowlist.
        if (!function_exists('curl_init')) {
            return '';
        }
        for ($redirect = 0; $redirect <= 3; $redirect++) {
            $parts = parse_url($avatarUrl);
            $host = strtolower((string) ($parts['host'] ?? ''));
            if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass'])
                || (isset($parts['port']) && (int) $parts['port'] !== 443)
                || !preg_match('/(?:^|\.)googleusercontent\.com$/D', $host)) {
                return '';
            }
            $body = '';
            $location = '';
            $ch = curl_init($avatarUrl);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_AVATAR_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                    if (stripos($line, 'Location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($ok === false) {
                return '';
            }
            if ($status >= 200 && $status < 300) {
                return $body;
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true) || $location === '') {
                return '';
            }
            $avatarUrl = str_starts_with($location, '/') && !str_starts_with($location, '//')
                ? 'https://' . $host . $location : $location;
        }
        return '';
    }

    /**
     * Downloads the Google avatar, enforces a size cap, and confirms the payload is really
     * an image before writing it to disk. Returns the generated filename, or '' if anything
     * about the download was rejected.
     */
    private function downloadCommunityBuilderAvatar(int $userId, string $avatarUrl): string
    {
        $imageContent = $this->fetchAvatarBytes($avatarUrl);

        if ($imageContent === '') {
            return '';
        }

        if (strlen($imageContent) > self::MAX_AVATAR_BYTES) {
            $this->log('warning', 'avatar_download', 'Avatar exceeds size limit');
            return '';
        }

        $imageInfo = @getimagesizefromstring($imageContent);
        $allowedMimes = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

        if ($imageInfo === false || !in_array($imageInfo['mime'] ?? '', $allowedMimes, true)) {
            $this->log('warning', 'avatar_download', 'Rejected: content is not a recognised image type');
            return '';
        }

        if ($imageInfo[0] < 1 || $imageInfo[1] < 1 || $imageInfo[0] > 4096 || $imageInfo[1] > 4096
            || $imageInfo[0] * $imageInfo[1] > 8000000) {
            $this->log('warning', 'avatar_download', 'Rejected image dimensions');
            return '';
        }
        $mime = $imageInfo['mime'];
        $extension = match ($mime) {
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'jpg',
        };

        $uploadDir = JPATH_ROOT . '/images/comprofiler/';

        if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
            $this->log('error', 'avatar_download', 'Failed to create upload directory: ' . $uploadDir);
            return '';
        }

        if (!is_writable($uploadDir)) {
            $this->log('error', 'avatar_download', 'Upload directory is not writable: ' . $uploadDir);
            return '';
        }

        if (extension_loaded('gd')) {
            // Normalise everything to JPEG so the stored file extension always matches its content.
            $jpegContent = $this->convertImageToJpeg($imageContent, $mime);

            if ($jpegContent !== null) {
                $avatarFileName = $userId . '_' . substr(md5(uniqid('', true)), 0, 13) . '.jpg';
                $destination = $uploadDir . $avatarFileName;

                if (file_put_contents($destination, $jpegContent) === false) {
                    $this->log('error', 'avatar_download', 'Failed to write avatar file: ' . $destination);
                    return '';
                }

                $thumbnail = $this->makeThumbnail($jpegContent, 100, 100);
                if ($thumbnail === null || file_put_contents($uploadDir . 'tn' . $avatarFileName, $thumbnail) === false) {
                    $this->log('warning', 'avatar_download', 'Failed to write avatar thumbnail: ' . $destination);
                }

                return $avatarFileName;
            }

            $this->log('warning', 'avatar_download', 'GD conversion failed, falling back to storing original bytes');
        } else {
            $this->log('info', 'avatar_download', 'GD extension not available, storing original image bytes as-is');
        }

        // GD unavailable (or conversion failed): still store the file, using its real
        // extension, rather than dropping the avatar entirely. It has already passed the
        // size cap and a genuine getimagesizefromstring() check above, so this is safe —
        // just not re-encoded/resized.
        $avatarFileName = $userId . '_' . substr(md5(uniqid('', true)), 0, 13) . '.' . $extension;
        $destination = $uploadDir . $avatarFileName;

        if (file_put_contents($destination, $imageContent) === false) {
            $this->log('error', 'avatar_download', 'Failed to write avatar file: ' . $destination);
            return '';
        }

        if (copy($destination, $uploadDir . 'tn' . $avatarFileName) === false) {
            $this->log('warning', 'avatar_download', 'Failed to write avatar thumbnail copy: ' . $destination);
        }

        return $avatarFileName;
    }

    private function convertImageToJpeg(string $imageContent, string $mime): ?string
    {
        $source = @imagecreatefromstring($imageContent);
        if ($source === false) {
            return null;
        }

        // Flatten transparency (PNG/WebP/GIF) onto white before JPEG export.
        $width = imagesx($source);
        $height = imagesy($source);
        $flattened = imagecreatetruecolor($width, $height);
        imagefill($flattened, 0, 0, imagecolorallocate($flattened, 255, 255, 255));
        imagecopy($flattened, $source, 0, 0, 0, 0, $width, $height);
        imagedestroy($source);

        ob_start();
        $ok = imagejpeg($flattened, null, 85);
        $jpeg = ob_get_clean();
        imagedestroy($flattened);

        return $ok ? $jpeg : null;
    }

    private function makeThumbnail(string $jpegContent, int $maxWidth, int $maxHeight): ?string
    {
        $source = @imagecreatefromstring($jpegContent);
        if ($source === false) {
            return null;
        }

        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        $ratio = min($maxWidth / $srcWidth, $maxHeight / $srcHeight, 1);
        $dstWidth = max(1, (int) round($srcWidth * $ratio));
        $dstHeight = max(1, (int) round($srcHeight * $ratio));

        $thumb = imagecreatetruecolor($dstWidth, $dstHeight);
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $dstWidth, $dstHeight, $srcWidth, $srcHeight);
        imagedestroy($source);

        ob_start();
        $ok = imagejpeg($thumb, null, 85);
        $thumbContent = ob_get_clean();
        imagedestroy($thumb);

        return $ok ? $thumbContent : null;
    }

}
