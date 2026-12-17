<?php

/*
|--------------------------------------------------------------------------
| OneDrive backup integration
|--------------------------------------------------------------------------
| Central Microsoft 365 Business account (owned by Techsols) that receives
| per-shop database backups. The Client ID/Secret come from an Azure / Entra
| app registration; tokens themselves live (encrypted) in onedrive_connections.
|
| .env keys:
|   ONEDRIVE_CLIENT_ID, ONEDRIVE_CLIENT_SECRET
|   ONEDRIVE_TENANT          (M365 Business: the tenant ID, or "organizations")
|   ONEDRIVE_REDIRECT_URI    (must match the Azure app registration exactly)
|   ONEDRIVE_ROOT_FOLDER     (base folder in the drive, default "TechsolsPOS")
|   ONEDRIVE_RETENTION       (how many backups to keep per shop)
|   BACKUP_ENCRYPTION_KEY    (passphrase; backups are AES-256 encrypted BEFORE upload)
*/

return [
    'client_id'     => env('ONEDRIVE_CLIENT_ID', ''),
    'client_secret' => env('ONEDRIVE_CLIENT_SECRET', ''),

    // For a single-tenant M365 Business account use the tenant ID (most secure) or
    // "organizations". "common" also allows personal accounts (handy for testing).
    'tenant'        => env('ONEDRIVE_TENANT', 'common'),

    'redirect_uri'  => env('ONEDRIVE_REDIRECT_URI', 'https://techsolspos.techsolsint.com/super-admin/onedrive/callback'),

    // Delegated scopes. offline_access is what yields a refresh_token (unattended uploads).
    'scopes'        => ['Files.ReadWrite', 'offline_access', 'User.Read'],

    'root_folder'   => env('ONEDRIVE_ROOT_FOLDER', 'TechsolsPOS'),
    'retention'     => (int) env('ONEDRIVE_RETENTION', 14),

    // Symmetric key used to encrypt each .sql before it leaves the server. Kept ONLY here,
    // never uploaded — so a OneDrive compromise exposes nothing. Falls back to APP_KEY if unset.
    'backup_key'    => env('BACKUP_ENCRYPTION_KEY', env('APP_KEY', '')),

    // Graph + login endpoints (rarely need overriding).
    'graph_base'    => 'https://graph.microsoft.com/v1.0',
    'login_base'    => 'https://login.microsoftonline.com',
];
