# Firebase Cloud Messaging setup

The staff and admission notification senders use FCM HTTP v1. Configure the
production PHP process with `GOOGLE_APPLICATION_CREDENTIALS` pointing to a
readable service-account JSON for the `sei-learning` Firebase project. Grant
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
delivery; it does not by itself prove that the phone displayed it.
