<?php
/** VersionTest: version parse, compare and tag ranking. */
final class VersionTest {
    public static function testCalverDetection(): void {
        T::eq('calver', Version::parse('2026.09.21')['scheme'], '2026.09.21 → calver');
        T::eq('calver', Version::parse('2026.09.21a')['scheme'], '2026.09.21a → calver (alpha suffix stripped)');
        T::eq('calver', Version::parse('2026.9.1.5')['scheme'], '2026.9.1.5 → calver (extra component dropped)');
        T::eq([2026, 9, 1], [Version::parse('2026.9.1.5')['y'], Version::parse('2026.9.1.5')['m'], Version::parse('2026.9.1.5')['d']], '2026.9.1.5 normalizes to 2026.9.1');
        // invalid date: not calver, and year-shape forbids semver → unknown
        T::eq('unknown', Version::parse('2026.13.40')['scheme'], '2026.13.40 → unknown (invalid date, not semver)');
        T::eq('semver', Version::parse('7.3.2')['scheme'], '7.3.2 → NOT calver (year sanity) → semver 7.3.2');
        T::eq([7, 3, 2], [Version::parse('7.3.2')['major'], Version::parse('7.3.2')['minor'], Version::parse('7.3.2')['patch']], '7.3.2 semver fields');
        T::eq([2026, 9, 21], [Version::parse('2026.09.21a')['y'], Version::parse('2026.09.21a')['m'], Version::parse('2026.09.21a')['d']], 'suffix version keeps parsed date');
        T::eq('calver', Version::parse('2025.12.31')['scheme'], '2025.12.31 → calver');
        T::eq('unknown', Version::parse('2099.13.01')['scheme'], '2099.13.01 invalid month → unknown');
    }

    public static function testSemverDetection(): void {
        $p = Version::parse('1.20.2');
        T::eq('semver', $p['scheme'], '1.20.2 → semver');
        T::eq([1, 20, 2], [$p['major'], $p['minor'], $p['patch']], '1.20.2 fields');
        $p = Version::parse('v3.2');
        T::eq('semver', $p['scheme'], 'v3.2 → semver');
        T::eq([3, 2, 0], [$p['major'], $p['minor'], $p['patch']], 'v3.2 → 3.2.0 (two-component padding)');
        $p = Version::parse('1.20.2-alpine');
        T::eq('semver', $p['scheme'], '1.20.2-alpine → semver');
        T::eq('alpine', $p['pre'], 'pre-release captured');
        T::eq('semver', Version::parse('1.0.0+build.7')['scheme'], 'build metadata parses');
        T::eq([1, 0, 0], [Version::parse('1.0.0+build.7')['major'], Version::parse('1.0.0+build.7')['minor'], Version::parse('1.0.0+build.7')['patch']], 'build metadata ignored in fields');
        T::eq('unknown', Version::parse('latest')['scheme'], 'latest → unknown');
        T::eq('unknown', Version::parse('beta9')['scheme'], 'beta9 → unknown');
    }

    public static function testSemverPrecedence(): void {
        // 0.9.10 < 0.10.0 numerically; strcmp would say the opposite —
        // asserting both proves the semver path is taken (documented OS divergence)
        T::eq(-1, Version::compare('0.9.10', '0.10.0'), '0.9.10 < 0.10.0 (semver path)');
        T::ok(strcmp('0.10.0', '0.9.10') < 0, 'strcmp would disagree (sanity: divergence is real)');
        // semver.org ordering chain
        $chain = ['1.0.0-alpha', '1.0.0-alpha.1', '1.0.0-alpha.beta', '1.0.0-beta',
                  '1.0.0-beta.2', '1.0.0-beta.11', '1.0.0-rc.1', '1.0.0'];
        for ($i = 0; $i < count($chain) - 1; $i++) {
            T::eq(-1, Version::compare($chain[$i], $chain[$i + 1]),
                "{$chain[$i]} < {$chain[$i + 1]}");
        }
        T::eq(0, Version::compare('1.0.0+build.1', '1.0.0+build.2'), 'build metadata ignored in precedence');
        T::eq(1, Version::compare('1.0.0', '1.0.0-rc.1'), 'release > pre-release');
        T::eq(-1, Version::compare('1.0.0-alpha.2', '1.0.0-alpha.10'), 'numeric identifiers compare numerically');
        T::eq(-1, Version::compare('1.0.0-alpha', '1.0.0-alpha.1'), 'more pre fields > fewer when prefix equal');
    }

    public static function testCompareRouting(): void {
        // calver×calver by date: strcmp would under-report non-zero-padded month
        T::eq(1, Version::compare('2026.10.1', '2026.9.1'), '2026.10.1 > 2026.9.1 by date');
        T::ok(strcmp('2026.10.1', '2026.9.1') < 0, 'strcmp would disagree (it under-reports a non-padded month)');
        T::eq(-1, Version::compare('2026.9.1', '2026.10.1'), '2026.9.1 < 2026.10.1 by date');
        T::eq(0, Version::compare('2026.09.21', '2026.9.21'), 'same date, zero-padded vs not → equal by date');
        // same-date suffix bump: tie-break by strcmp
        T::eq(1, Version::compare('2026.09.21a', '2026.09.21'), 'same-date letter suffix counts');
        // semver×semver by precedence
        T::eq(1, Version::compare('2.0.0', 'v1.9.9'), 'semver precedence 2.0.0 > 1.9.9');
        // mixed / unknown → strcmp compatibility
        T::eq(-1, Version::compare('abc', 'abd'), 'unknown pair strcmp abc < abd');
        T::eq(1, Version::compare('abd', 'abc'), 'unknown pair strcmp abd > abc');
        T::eq((strcmp('2026.09.21', '1.20.2') > 0 ? 1 : -1), Version::compare('2026.09.21', '1.20.2'), 'mixed calver×semver → strcmp');
        T::eq(1, Version::compare('latest', '1.0.0'), 'unknown×semver → strcmp (l > 1)');
        T::eq(-1, Version::compare('1.0.0', 'latest'), 'symmetric strcmp fallback');
    }

    public static function testShaped(): void {
        /* display identity is NOT parse(): a human reads these as versions */
        T::eq(true, Version::shaped('0.60.471.0'), 'four numeric fields still read as a version');
        T::eq(true, Version::shaped('v0.60.471.0'), '...with a v prefix too');
        T::eq('unknown', Version::parse('0.60.471.0')['scheme'], 'parse() refuses the same string — display must not depend on it');
        T::eq(true, Version::shaped('1.40.1'), 'semver-shaped is shaped');
        T::eq(true, Version::shaped('2026.10.14'), 'calver-shaped is shaped');
        T::eq(true, Version::shaped('18'), 'a single-field numeric tag is shaped (postgres:18)');
        T::eq(true, Version::shaped('1.2.3-rc.1'), 'a prerelease suffix is shaped');
        /* build-system version stamps with a word prefix */
        T::eq(true, Version::shaped('dev_3.03.00_2026_10_26T12_26_17z'), 'tdarr build stamp is shaped');
        T::eq(true, Version::shaped('RELEASE.2026-08-06T00-00-00Z'), 'minio release stamp is shaped');
        /* ...and these are not versions at all */
        T::eq(false, Version::shaped('latest'), 'a rolling word is not shaped');
        T::eq(false, Version::shaped('alpine'), 'a plain word is not shaped');
        T::eq(false, Version::shaped('master-omnibus'), 'a branch-name label is not shaped');
        T::eq(true, Version::shaped('pg16'), 'letters then digits is shaped (pgvector:pg16)');
        T::eq(false, Version::shaped('vllm/vllm-openai:v5df63a7203cdb9328d824a27b682e77c7b9928be'), 'an image ref is not shaped');
        T::eq(false, Version::shaped(''), 'empty is not shaped');
        T::eq(false, Version::shaped('sha256:abc'), 'a digest is not shaped');
        T::eq(false, Version::shaped('1.x'), 'mixed fields are not shaped');
    }

    public static function testLabelVersion(): void {
        /* plain labels pass through */
        T::eq('v1.4.3', Version::labelVersion('v1.4.3'), 'a plain version label is the version');
        T::eq('1.43.5.11079-b3b13e506-ls330', Version::labelVersion('1.43.5.11079-b3b13e506-ls330'), 'a build-stamped label too');
        /* the vLLM disease: the label is a whole image ref — the version is
           the part after the last colon */
        T::eq('v0.33.0', Version::labelVersion('vllm/vllm-openai:v0.33.0'), 'an image-ref label yields its version part');
        T::eq(null, Version::labelVersion('vllm/vllm-openai:v5df63a7203cdb9328d824a27b682e77c7b9928be'),
            '...unless the part after the colon is a commit, not a version');
        /* labels that are no version at all */
        T::eq(null, Version::labelVersion('master-omnibus'), 'a branch name is no version');
        T::eq(null, Version::labelVersion('latest'), 'a rolling word is no version');
        T::eq(null, Version::labelVersion(''), 'empty is no version');
        T::eq(null, Version::labelVersion(null), 'null is no version');
    }

    public static function testCalverTs(): void {
        $p = Version::parse('2026.10.01');
        T::eq(gmmktime(0, 0, 0, 10, 1, 2026), Version::calverTs($p), 'calverTs = UTC midnight');
        T::eq(null, Version::calverTs(Version::parse('1.2.3')), 'non-calver → null');
    }

    public static function testRankSeparatesVersionTagsFromBuildStamps(): void {
        /* the version itself outranks every other shape */
        T::eq(3, Version::rank('0.9.73'), 'a semver tag is the strongest identity');
        T::eq(3, Version::rank('v1.4.3'), 'the v prefix changes nothing');
        T::eq(2, Version::rank('2026.11.1'), 'a calver tag is a version too');
        /* dotted but not parseable: still a version to a human */
        T::eq(1, Version::rank('version-3.1.6.5079'), 'linuxserver style keeps rank 1');
        T::eq(1, Version::rank('6.4.4.10685-ls324'), 'a four-field build keeps rank 1');
        T::eq(1, Version::rank('alpine3.24'), 'a word plus a dotted number keeps rank 1');
        /* build-id stamps name a build, not a version of the software */
        T::eq(0, Version::rank('sha-6f5d2f60a01a'), 'archivebox sha- stamp ranks 0');
        T::eq(0, Version::rank('build-5f7c473b5a6459ff'), 'a build- stamp ranks 0');
        T::eq(0, Version::rank('latest'), 'a channel word ranks 0: it is not shaped');
    }

    public static function testBaseImageLabelsAreNotTheAppsOwnVersion(): void {
        /* drawio: labels inherited from ubuntu say 26.04, its own tags say 32.6.1 */
        T::eq(null, Version::ownVersion('26.04', 'ubuntu', 'drawio'),
            'a distro title in the label pair means the version belongs to the base');
        T::eq(null, Version::ownVersion('26.04', 'PhotoPrism® Plus (Ubuntu 26.04 LTS)', 'photoprism'),
            'the distro name inside a longer title still gives it away');
        /* an app that names itself keeps its label */
        T::eq('13.0.2', Version::ownVersion('13.0.2', 'MariaDB Database', 'mariadb'),
            'a title that is not a distro name is the image speaking for itself');
        T::eq('0.16.6', Version::ownVersion('0.16.6', 'securo', 'securo-backend'),
            'a product title keeps the version');
        /* a row running the distro image itself is not a base stamp */
        T::eq('24.04', Version::ownVersion('24.04', 'ubuntu', 'ubuntu'),
            'ubuntu itself keeps its own version');
        /* handbrake: no title, but ref.name names the base */
        T::eq(null, Version::ownVersion('22.04', null, 'handbrake-nvenc', 'ubuntu'),
            'ref.name stands in when the image sets no title');
        /* fireshare: its own title outranks an inherited ref.name */
        T::eq('v1.9.0', Version::ownVersion('v1.9.0', 'fireshare', 'fireshare', 'ubuntu'),
            'a product title wins over ref.name');
        /* no title and no ref.name: behave like labelVersion */
        T::eq('1.2.3', Version::ownVersion('1.2.3', null, 'app'), 'no name field, no guard');
        T::eq(null, Version::ownVersion('latest', 'app', 'app'), 'a channel word is still no version');
    }

    public static function testTagIdentitySeesThroughBuildSuffixes(): void {
        $id = Version::tagIdentity('version-4.0.20.3014');
        T::eq('4.0.20.3014', $id['core'], 'a noise prefix is dropped before the core');
        T::eq(null, $id['channel'], 'version- is not a channel');
        T::ok(!$id['prerelease'], 'and it is not a pre-release');
        T::eq('6.4.4.10685', Version::tagIdentity('6.4.4.10685-ls325')['core'],
            'a linuxserver build suffix leaves the core alone');
        T::eq('261029', Version::tagIdentity('261029-963b58c50')['core'],
            'a commit suffix leaves the core alone');
        T::eq('2.7.6', Version::tagIdentity('v2.7.6-amd64')['core'],
            'an arch suffix leaves the core alone, and v is noise');
        /* guards */
        T::ok(Version::tagIdentity('v2.1.0-rc1')['prerelease'], 'rc1 is a pre-release');
        T::ok(Version::tagIdentity('beta2')['prerelease'], 'beta2 is a pre-release');
        T::eq('develop', Version::tagIdentity('develop-7.0.1.10859-ls276')['channel'],
            'develop is a channel, not noise');
        T::ok(Version::tagIdentity('nightly-7.0.1.10859-ls32')['prerelease'], 'nightly is a pre-release');
        T::ok(!Version::stableTag('v1.2066-Beta'), 'a Beta tag is not stable');
        T::ok(Version::stableTag('4.0.20.3014-ls2'), 'a linuxserver stable build is stable');
    }
    /* One digest can carry several spellings of the same build. A floating
       major tag names the LINE, a canonical semver names the RELEASE, and two
       identities collide when they agree at the precision they share. */
    public static function testReleaseIdentityVersusLineAndStamp(): void {
        T::eq(false, Version::releaseTag('6'), 'a bare major is a line pointer, not a release');
        T::eq(false, Version::releaseTag('18'), 'nor is any other one- or two-digit major');
        T::eq(false, Version::releaseTag('6-standalone'), 'a variant of the line is still the line');
        T::eq(true, Version::releaseTag('6.3.0'), 'a dotted release is a release');
        T::eq(true, Version::releaseTag('261007'), 'a date stamp IS the identity (photoprism)');
        T::eq(true, Version::releaseTag('6.4.4.10685-ls325'), 'a four-field build identity is a release');
        T::eq(false, Version::releaseTag('sha-6f5d2f60a01a'), 'a build-id stamp is not');
        T::eq(false, Version::releaseTag('latest'), 'a channel word is not');

        T::eq(4, Version::specificity('6.4.4.10685-ls325'), 'four fields');
        T::eq(3, Version::specificity('6.4.4'), 'three fields');
        T::eq(1, Version::specificity('6'), 'one field');
        T::eq(4, Version::specificity('version-6.4.4.10685'), 'the version- prefix adds no field');

        T::eq(true, Version::canonical('6.3.0'), 'plain three-field semver is canonical');
        T::eq(true, Version::canonical('v6.3.0'), 'the v prefix changes nothing');
        T::eq(false, Version::canonical('6.3.0.3423543'), 'a fourth field is a stamp around it');
        T::eq(false, Version::canonical('6.3.0-ls25'), 'a build suffix is a decoration');
        T::eq(false, Version::canonical('6.3'), 'two fields are not a canonical release');

        T::eq(true, Version::sameRelease('6.4.4', '6.4.4.10685-ls324'),
            'the line and the build tag of one release collide');
        T::eq(true, Version::sameRelease('6.3.0', '6.3.0'), 'identical identities collide');
        T::eq(false, Version::sameRelease('6.4.4', '6.4.5'), 'a version step does not collide');
        T::eq(false, Version::sameRelease('6.2.0', '6.3.0'), 'a minor step does not collide');
        T::eq(false, Version::sameRelease('0.9.73', '0.9.7'), 'a patch step does not collide');

        T::eq('6.4.4', Version::prefix3('6.4.4.10685-ls325'), 'the X.Y.Z form of a four-field build');
        T::eq('0.60.471', Version::prefix3('0.60.471.0'), 'the X.Y.Z form of a dotted build id');
        T::eq(null, Version::prefix3('6.4.4'), 'a three-field identity has no shorter form');
        T::eq(null, Version::prefix3('261007'), 'nor does a one-field date stamp');
    }
}
