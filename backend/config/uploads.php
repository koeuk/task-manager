<?php

return [
    'avatar_disk' => env('AVATAR_DISK', 'public'),
    'logo_disk' => env('LOGO_DISK', env('AVATAR_DISK', 'public')),
    'attachment_disk' => env('TASK_ATTACHMENTS_DISK', 'local'),
];
