<?php
// Rollout is opt-in so existing clients remain usable until the new app is deployed.
function staff_client_blocked($enabled, $client)
{
    return $enabled && $client !== 'flutter-staff-v1';
}
