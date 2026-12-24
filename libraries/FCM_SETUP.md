# Firebase Cloud Messaging setup

The staff and admission notification senders use FCM HTTP v1. Configure the
production PHP process with `GOOGLE_APPLICATION_CREDENTIALS` pointing to a
readable service-account JSON for the `plasma-97505` Firebase project. Grant
the service account permission to send Firebase Cloud Messaging messages.

Keep the JSON outside the web root and source control, restrict its permissions
to the PHP service user, and configure the variable in the actual PHP-FPM,
Apache, or hosting environment (a shell variable alone may not reach PHP).
Enable the Firebase Cloud Messaging API in the project. PHP needs the cURL and
OpenSSL extensions and outbound HTTPS access to Google.

Deploy `Fcm_sender.php` together with the modified controllers and model.
After deployment, sign in to the staff app to register its current FCM token,
allow notifications, and trigger a staff action that sends a push. Check both
foreground and background delivery. FCM configuration and HTTP errors are
reported in the CodeIgniter application log without logging device tokens or
credentials. A successful FCM response means the message was accepted for
delivery. It does not by itself prove that the phone displayed it.

## Notification taps

Keep chat, storage and authentication on `sei-learning`. Each installation
must register its own FCM token from `plasma-97505`. Existing tokens from the
old project cannot be reused. Staff and student login register a token when
one is available. Admission decisions use the device token originally supplied
by the application submitter.

Send `screen` in the FCM data payload. Use `recipient_id` for the intended staff
or student account when known and `record_id` for the saved record. The app
checks the signed-in account, module permissions and the list returned by
the ordinary screen before opening a detail. Test with the signed-in staff
account's own device using `POST notificationtest/send` for the dashboard.
Check both an active app and a cold launch that requires sign-in.
