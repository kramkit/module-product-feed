# Explicit FTPS delivery

Use explicit FTPS for recipients that accept encrypted FTP uploads. The module requests TLS on the control channel before authentication and also requires TLS on the passive data channel. The recipient must accept TLS 1.2 or newer and present a valid certificate for the configured host. PHP cURL uses its default trust store or the bundle set in `curl.cainfo`. Use a separate receiver account with access to only the intended destination directory.

Add this entry within the top-level `kramkit_feed_remote` array in `app/etc/env.php`.

```php
'partner-feed' => [
    'enabled' => true,
    'automatic' => false,
    'profile_id' => 4,
    'type' => 'ftps',
    'host' => 'feeds.example.com',
    'port' => 21,
    'path' => '/incoming/profile-4-{run}.{ext}',
    'username' => 'profile4',
    'password_env' => 'PRODUCT_FEED_PARTNER_FTPS_PASSWORD',
],
```

Set the password in the environment available to the Magento CLI and cron. Use a bare hostname or IP address covered by the certificate. The port defaults to 21. The path is absolute within the receiver's FTP root, with `{run}` required in the filename for a separate destination per publication. The optional `{ext}` uses the profile’s verified file format. Provision the destination directory before the first upload. The server must support passive, binary transfers and permit command access for upload, file size, rename and temporary file cleanup in that directory.

The worker uploads the approved file to a temporary `.part` name in the same directory, checks that the server reports the same byte count, then renames it to the final run-specific path. A retry of the same run uses the same final path. The server determines whether its rename may replace an existing name. Configure the receiver to import only final feed filenames and to age out abandoned `.part` files. The worker attempts to remove its temporary file if a transfer fails. An `ftps_cleanup_unconfirmed` error requires checking the destination before retrying.

Files are limited to 512 MiB with a 60-second upload time limit. TLS, authentication and command rejection errors require checking the receiver settings or account permissions. Temporary transport errors use the normal remote delivery retry policy. The server’s byte count confirms transfer length. Review the recipient’s import status to confirm it processed the feed successfully.

Keep automatic delivery off until you have reviewed the destination and tested an approved publication using the [connection operations](Connections.md#operations).
