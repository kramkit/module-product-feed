# Transactional feed email

Product Feed can send optional Magento transactional email to an explicit allowlist of operators. Email is disabled by default. Enable email in deployment configuration and choose the store view and events for each participating profile. Magento resolves the sender identity and template in that store view.

Add a top-level entry in `app/etc/env.php`.

```php
'kramkit_feed_notifications' => [
    'enabled' => true,
    'profiles' => [
        4 => [
            'store_id' => 2,
            'sender' => 'general',
            'recipients' => ['catalog-operations@example.com'],
            'events' => ['blocked', 'failed', 'review', 'remote_failure'],
        ],
    ],
],
```

Use the numeric profile ID as the array key and the numeric store view ID currently assigned to the profile. If a profile changes store views, review the address allowlist and update its store view ID before mail can resume. Configure the sender under **Stores > Configuration > General > Store Email Addresses**. The optional `sender` defaults to `general`. Available identities are `general`, `sales`, `support`, `custom1` and `custom2`. List up to ten individual email addresses per profile. Each address receives its own message. Invalid settings for a profile suppress its email.

| Event | When email is attempted |
| --- | --- |
| `published` | A feed run publishes successfully, including an approved review candidate. |
| `blocked` | Feed validation blocks publication. |
| `failed` | A feed run ends in failure. |
| `review` | A publication is waiting for a manual decision. |
| `remote_success` | The accepted file has been uploaded and its delivery recorded. API submission and readiness do not confirm delivery and produce no success email. |
| `remote_failure` | A remote connection of any type reaches terminal failure, including after its retries are exhausted. Scheduled retries, pending acceptance and intermediate states do not send email. |

Messages include the outcome and numeric identifiers. Product details, private feed links, destination credentials, error payloads, and other recipients are excluded. Review the details in Magento Admin.

Magento records the newest attempted run separately for each scope and event. Replaying the same or an older run for that event does not send another email. Review and publication are separate events for the same run. A delivery can have a failure and a later successful upload. A mail error is logged without addresses and does not change the feed or remote delivery outcome. The module reserves the attempt before handing it to Magento mail and does not retry it automatically after a mail failure.
