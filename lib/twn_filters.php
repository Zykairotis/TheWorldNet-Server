<?php
/** SkyrimNet 1.3.1 rule equivalents. These helpers have no runtime side effects. */

/** Return null when the whole line is suppressed, otherwise return the original line. */
function twnDialogueRuleFilter(string $text): ?string
{
    // Source priorities: heavy breathing 0, combat grunts 10, invisible continuation 20.
    $rules = [
        '/^\(Heavy breathing - sprinting\)$/D',
        '/^(?:Rrargh!|Hrargh!|Unnff!|Yeargh!|Rargh!|Hyargh!|Nyargh!|Yiiee!|Hunh!|Grrarrgh!|Aghh\.\.|Nuhn!|Aggh!|Oof!|Arrggh!|Gah!|Wagh!|Unh!|Yeeeaarrggh!|Hhyyaarrgghh!|Nnnyyaarrgghh!)$/D',
        '/^\(Invisible Continues Linked to Self\)$/D',
    ];
    foreach ($rules as $rule) {
        $text = preg_replace($rule, '', $text);
    }
    return $text === '' ? null : $text;
}

/**
 * Apply explicit race/faction lists only. Inputs are editor IDs, not display names.
 * A false result is a blacklist match; true is not proof of speech capability.
 * Blacklist wins on conflicting whitelist/blacklist entries (source precedence unverified).
 */
function twnActorMayTalk(string $race, array $factions): bool
{
    $factions = array_map('strtolower', $factions);
    if (in_array('skyrimnet_actorblacklistfaction', $factions, true)) {
        return false;
    }
    if (in_array('paarthurnaxfaction', $factions, true) || in_array('skyrimnet_actorwhitelistfaction', $factions, true)) {
        return true;
    }
    return !in_array(strtolower($race), ['aclracecat', 'dograce', 'wolfrace', 'manakinrace'], true);
}

if (PHP_SAPI === 'cli' && isset($_SERVER['SCRIPT_FILENAME']) && realpath($_SERVER['SCRIPT_FILENAME']) === __FILE__) {
    $grunts = ['Rrargh!', 'Hrargh!', 'Unnff!', 'Yeargh!', 'Rargh!', 'Hyargh!', 'Nyargh!', 'Yiiee!', 'Hunh!', 'Grrarrgh!', 'Aghh..', 'Nuhn!', 'Aggh!', 'Oof!', 'Arrggh!', 'Gah!', 'Wagh!', 'Unh!', 'Yeeeaarrggh!', 'Hhyyaarrgghh!', 'Nnnyyaarrgghh!'];
    $checks = [];
    foreach (array_merge($grunts, ['(Heavy breathing - sprinting)', '(Invisible Continues Linked to Self)', '']) as $sample) {
        $checks[] = twnDialogueRuleFilter($sample) === null;
    }
    foreach (['Hello.', 'Oof! Again.', 'oof!', "Oof!\n"] as $sample) {
        $checks[] = twnDialogueRuleFilter($sample) === $sample;
    }
    foreach (['ACLRaceCat', 'DogRace', 'WolfRace', 'ManakinRace'] as $race) {
        $checks[] = !twnActorMayTalk($race, []);
    }
    $checks[] = twnActorMayTalk('DragonRace', ['PaarthurnaxFaction']);
    $checks[] = twnActorMayTalk('DogRace', ['SkyrimNet_ActorWhitelistFaction']);
    $checks[] = !twnActorMayTalk('NordRace', ['SkyrimNet_ActorBlacklistFaction']);
    $checks[] = twnActorMayTalk('NordRace', []);
    $failures = count(array_filter($checks, static fn ($ok) => !$ok));
    echo count($checks) . ' checks, ' . $failures . " failures\n";
    exit($failures ? 1 : 0);
}
