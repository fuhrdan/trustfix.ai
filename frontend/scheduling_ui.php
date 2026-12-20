<?php
// Shared presentation helpers. No API secrets or standalone output.
function scEscape($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function scSuccess($response): bool
{
    if (!is_array($response)) { return false; }
    $code = (int)($response['_http_code'] ?? 0);
    return $code >= 200 && $code < 300;
}
function scError($response): string
{
    if (!is_array($response)) { return 'Scheduling is unavailable. Refresh or try again later.'; }
    $errors = $response['errors'] ?? [];
    if (is_array($errors)) {
        foreach ($errors as $messages) {
            if (is_array($messages) && isset($messages[0]) && is_string($messages[0])) {
                return $messages[0];
            }
        }
    }
    foreach (['message', 'error'] as $key) {
        if (isset($response[$key]) && is_string($response[$key])) {
            return $response[$key];
        }
    }
    return 'Scheduling is unavailable. Refresh or try again later.';
}
function scInput(array $input, string $key, string $default = ''): string
{
    return is_string($input[$key] ?? null) ? $input[$key] : $default;
}
function scZone(string $value): string
{
    return in_array($value, DateTimeZone::listIdentifiers(), true) || $value === 'UTC' ? $value : 'UTC';
}
// The UI currently offers only the four primary US time zones.
// scZone() above remains general-purpose for historical records.
function scUsZones(): array
{
    return [
        'America/New_York' => 'Eastern (East Coast)',
        'America/Chicago' => 'Central',
        'America/Denver' => 'Mountain',
        'America/Los_Angeles' => 'Pacific (West Coast)',
    ];
}
function scUiZone(string $value, string $fallback = 'America/Denver'): string
{
    $zones = scUsZones();
    return isset($zones[$value]) ? $value : (isset($zones[$fallback]) ? $fallback : 'America/Denver');
}
function scSelectZone(string $zone, string $id = 'timezone'): void
{
    $zone = scUiZone($zone);
    echo '<label for="'.scEscape($id).'">Time zone</label><select name="timezone" id="'.scEscape($id).'">';
    foreach (scUsZones() as $option => $label) {
        echo '<option value="'.scEscape($option).'"'.($option === $zone ? ' selected' : '').'>'.scEscape($label).'</option>';
    }
    echo '</select><button class="sc-link" type="button" hidden style="display:none" data-zone-target="'.scEscape($id).'">Use device time zone</button>';
}
function scLocal(?string $value, string $zone, string $format = 'D, M j, g:i A T'): string
{
    if (!$value) { return '—'; }
    return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone(scZone($zone)))->format($format);
}
function scLabel(string $status): string
{
    return ['proposed'=>'Awaiting confirmation','confirmed'=>'Confirmed','in_progress'=>'In progress',
        'finished'=>'Visit finished','cancelled'=>'Cancelled'][$status] ?? ucfirst(str_replace('_', ' ', $status));
}
function scZoneScript(): void
{
    echo '<script>
    (function(){
        var aliases = {"US/Eastern":"America/New_York","US/Central":"America/Chicago",
            "US/Mountain":"America/Denver","US/Pacific":"America/Los_Angeles"};
        var device = Intl.DateTimeFormat().resolvedOptions().timeZone;
        var zone = aliases[device] || device;
        document.querySelectorAll("[data-zone-target]").forEach(function(button){
            var select = document.getElementById(button.dataset.zoneTarget);
            if (select && Array.from(select.options).some(function(o){return o.value === zone;})) {
                button.hidden = false;
                button.style.removeProperty("display");
                button.addEventListener("click",function(){select.value = zone;});
            }
        });
    })();
    </script>';
}
