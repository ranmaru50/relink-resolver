<?php
// tests/L2/Stage1JcsCanonicalizationTest.php
// RFC 8785 JCS 正準化のテスト（spec resolver-l2-0.1-draft §7.3、付録 A.2/A.3/A.4）。
// 付録 A と Conformance Catalog §10 の pinned canonical string を verbatim で主張する。
// カバレッジ対象: L2-PRO（正準シリアライズ・署名バイト）、wire 正準性は L2-VER-046。

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Relink\Resolver\Domain\L2\CanonicalizationException;
use Relink\Resolver\Domain\L2\JcsCanonicalizer;

require_once __DIR__ . '/L2Fixtures.php';

final class Stage1JcsCanonicalizationTest extends TestCase
{
    /**
     * @return Generator<array{string, string}>
     */
    public static function canonicalVectorProvider(): Generator
    {
        foreach (L2Fixtures::signedVectors() as $vector) {
            yield [$vector['id'], $vector['canonical']];
        }
    }

    /**
     * pinned canonical string を json_decode → canonicalize すると verbatim に一致する。
     * 該当: 付録 A.2 (Vector1), A.3 (Vector2), A.4 (Vector3/V3b), Record0..6,
     * Trail2/5/6, S5..S8, Record4A..5V, S9 family (Catalog §10)。
     */
    #[DataProvider('canonicalVectorProvider')]
    public function testPinnedCanonicalStringsSurviveCanonicalRoundTrip(string $id, string $canonical): void
    {
        $decoded = json_decode($canonical, true);
        $this->assertIsArray($decoded, $id . ' must decode to an object');

        // canonicalize(json_decode(canonical)) === pinned canonical（再計算しない）
        $this->assertSame($canonical, JcsCanonicalizer::canonicalize($decoded), $id);
    }

    /**
     * A.4: object メンバ名は UTF-16 code unit 順でソートする。
     * スカラー code point 順（U+E000 < U+1F600）では A.4 の pinned 文字列と異なる。
     */
    public function testNonBmpKeysSortByUtf16CodeUnitOrderNotCodePointOrder(): void
    {
        $scrambled = [
            "\u{E000}" => 4,
            'z' => 1,
            "\u{1F600}" => 3,
            'a' => 1,
            "\u{00E9}" => 2,
        ];

        // pinned A.4 order: a(0061) < z(007A) < U+00E9 < U+1F600(D83D DE00) < U+E000
        $pinnedOrder = '{"a":1,"z":1,"' . "\u{00E9}" . '":2,"' . "\u{1F600}" . '":3,"' . "\u{E000}" . '":4}';
        $this->assertSame($pinnedOrder, JcsCanonicalizer::canonicalize($scrambled));

        // A.4 記載: scalar code point 順（57344 < 128512）は別の文字列になりこのベクトルに失敗する
        $scalarOrderString = '{"a":1,"z":1,"' . "\u{00E9}" . '":2,"' . "\u{E000}" . '":4,"' . "\u{1F600}" . '":3}';
        $this->assertNotSame($pinnedOrder, $scalarOrderString, 'scalar code-point order must differ from UTF-16 code-unit order (A.4)');
    }

    /**
     * A.4 Vector3: extUnicode を scrambled 順で構築しても pinned canonical に一致する。
     */
    public function testVector3PinnedCanonicalIncludesUtf16OrderedExtUnicode(): void
    {
        $payload = [
            'algorithm' => 'ed25519',
            'anchorId' => '550e8400-e29b-41d4-a716-446655440000',
            'descriptionLocation' => 'https://sensors.example/thermal/42/ar-xml',
            'entityId' => 'urn:relink:entity:thermal-sensor-42',
            'epochId' => 'epoch-0',
            'expiresAt' => 1770000000,
            'extExample' => ['z' => 1, 'a' => [2, 3]],
            'extUnicode' => ["\u{E000}" => 4, 'z' => 1, "\u{1F600}" => 3, 'a' => 1, "\u{00E9}" => 2],
            'generation' => 7,
            'issuedAt' => 1769996400,
            'keyId' => 'ECMERdvpV0k',
            'l2Version' => '0.1',
            'lifecycleStatus' => 'active',
            'statementType' => 'resolution',
        ];

        $this->assertSame(L2Fixtures::signedVectors()[2]['canonical'], JcsCanonicalizer::canonicalize($payload));
    }

    /**
     * V3b (A.4): U+2028 / U+2029 / U+007F は raw で出力、tab は \t にエスケープする。
     * （§7.3 / RFC 8785 §3.2.2.2）
     */
    public function testV3bEscapesTabButKeepsU2028U2029U007FRaw(): void
    {
        $payload = [
            'algorithm' => 'ed25519',
            'anchorId' => '550e8400-e29b-41d4-a716-446655440000',
            'descriptionLocation' => 'https://sensors.example/thermal/42/ar-xml',
            'entityId' => 'urn:relink:entity:thermal-sensor-42',
            'epochId' => 'epoch-0',
            'expiresAt' => 1770000900,
            'generation' => 2,
            'issuedAt' => 1769997300,
            'keyId' => 'ECMERdvpV0k',
            'l2Version' => '0.1',
            'lifecycleStatus' => 'active',
            'note' => "lineA\u{2028}lineB\u{2029}del\u{007F}tab\tend",
            'statementType' => 'resolution',
        ];

        $this->assertSame(L2Fixtures::signedVectors()[3]['canonical'], JcsCanonicalizer::canonicalize($payload));
    }

    /**
     * §3.2.2.2 エスケープ: " と \ は短縮形、C0 は \b \t \n \f \r の短縮形、
     * それ以外の C0 は小文字 hex の \uXXXX、printable な非 ASCII と raw U+2028/2029/007F は raw。
     *
     * @return Generator<array{string, string}>
     */
    public static function escapeProvider(): Generator
    {
        yield ["\x00", '"\u0000"'];
        yield ["\x01", '"\u0001"'];
        yield ["\x08", '"\b"'];
        yield ["\x09", '"\t"'];
        yield ["\x0A", '"\n"'];
        yield ["\x0B", '"\u000b"'];
        yield ["\x0C", '"\f"'];
        yield ["\x0D", '"\r"'];
        yield ["\x1F", '"\u001f"'];
        yield ['"', '"\""'];
        yield ['\\', '"\\\\"'];
        yield ["\x7F", '"' . "\x7F" . '"'];
        yield ["\u{2028}", '"' . "\u{2028}" . '"'];
        yield ["\u{2029}", '"' . "\u{2029}" . '"'];
        yield ["\u{00E9}", '"' . "\u{00E9}" . '"'];
        yield ["\u{1F600}", '"' . "\u{1F600}" . '"'];
    }

    #[DataProvider('escapeProvider')]
    public function testMinimalEscapingPerRfc8785(string $input, string $expected): void
    {
        $this->assertSame($expected, JcsCanonicalizer::canonicalize($input));
    }

    /**
     * ES2026 Number toString の最短表現（§7.3）。
     *
     * @return Generator<array{int|float, string}>
     */
    public static function numberProvider(): Generator
    {
        yield [1.0, '1'];
        yield [0.0, '0'];
        yield [-0.0, '0'];
        yield [42.0, '42'];
        yield [0.0001, '0.0001'];
        yield [0.001, '0.001'];
        // P1-2 (PR #31 review round 2): ES262 fixed-point branch is -6 < n <= 0, so
        // 1e-5 (n = -4) and 1e-6 (n = -5, RFC 8785 Appendix B boundary vector) are
        // fixed-point decimal forms, while 1e-7 (n = -6) is the exponential form.
        yield [1e-5, '0.00001'];
        yield [1e-6, '0.000001'];
        yield [1e-7, '1e-7'];
        yield [1e20, '100000000000000000000'];
        yield [1e21, '1e+21'];
        yield [1.23456789e17, '123456789000000000'];
        yield [0.123, '0.123'];
        yield [-1.5, '-1.5'];
        yield [-0.000001, '-0.000001'];
        yield [3.141592653589793, '3.141592653589793'];
        yield [7, '7'];
        yield [-1, '-1'];
        // P1-1 (PR #31 review round 4, RFC 8785 §3.2.2.3 / §7.3): ALL JSON numbers are
        // canonicalized under IEEE-754 binary64 semantics, not verbatim PHP storage types.
        // PHP_INT_MAX = 2^63 − 1 is NOT representable as a double; the nearest binary64
        // value is 2^63. In the binade [2^63, 2^64) the spacing is 1024, so the shortest
        // ES262 round-trip digits (k = 16, n = 19) are 9223372036854776000 — the shortest
        // decimal whose parse-back lands on 2^63 (distance 192, next neighbour 832).
        yield [PHP_INT_MAX, '9223372036854776000'];
        // 2^53 − 1 is exactly representable in binary64 and stays canonical as written.
        yield [9007199254740991, '9007199254740991'];
        // In the binade [2^59, 2^60) the binary64 spacing is 128: 1000000000000000100 and
        // 1000000000000000128 both parse to the SAME double (1000000000000000128). The
        // shortest ES262 round-trip digits for that double are 1000000000000000100
        // (k = 17, n = 19: '10000000000000001' + 2 zeros parses back to the double,
        // distance 28 vs 100 to 1e18), so 1000000000000000100 is canonical and the
        // 19-digit exact form 1000000000000000128 is NOT canonical. 1000000000000000001
        // (1e18 + 1) rounds to 1e18, whose shortest ES262 form is 1000000000000000000.
        yield [1000000000000000100, '1000000000000000100'];
        yield [1000000000000000128, '1000000000000000100'];
        yield [1000000000000000001, '1000000000000000000'];
        yield [1000000000000000000, '1000000000000000000'];
        yield [1e18, '1000000000000000000'];
    }

    #[DataProvider('numberProvider')]
    public function testNumbersUseShortestEs262Form(int|float $input, string $expected): void
    {
        $this->assertSame($expected, JcsCanonicalizer::canonicalize($input));
    }

    /** @return Generator<string, array{string, string}> */
    public static function binary64BoundaryProvider(): Generator
    {
        // ECMAScript Number::toString vectors; include the power of two and adjacent ULPs.
        yield '3d2fffffffffffff' => ['3d2fffffffffffff', '5.684341886080801e-14'];
        yield '3d30000000000000' => ['3d30000000000000', '5.684341886080802e-14'];
        yield '3d30000000000001' => ['3d30000000000001', '5.684341886080803e-14'];
        yield 'bd30000000000000' => ['bd30000000000000', '-5.684341886080802e-14'];
        yield '0000000000000001' => ['0000000000000001', '5e-324'];
        yield '000fffffffffffff' => ['000fffffffffffff', '2.225073858507201e-308'];
        yield '0010000000000000' => ['0010000000000000', '2.2250738585072014e-308'];
        yield '7fefffffffffffff' => ['7fefffffffffffff', '1.7976931348623157e+308'];
        yield '43143ff3c1cb0959' => ['43143ff3c1cb0959', '1424953923781206.2'];
    }

    #[DataProvider('binary64BoundaryProvider')]
    public function testBinary64BoundariesUseShortestEs262Form(string $bits, string $expected): void
    {
        $bytes = hex2bin($bits);
        $this->assertNotFalse($bytes);
        $unpacked = unpack('Evalue', $bytes);
        $this->assertIsArray($unpacked);
        $value = $unpacked['value'];
        $this->assertIsFloat($value);
        $this->assertSame($expected, JcsCanonicalizer::canonicalize($value));
    }

    public function testShortestSerializationDoesNotDependOnOrChangeIniPrecision(): void
    {
        $original = ini_set('serialize_precision', '3');
        $this->assertNotFalse($original);
        try {
            $this->assertSame('5.684341886080802e-14', JcsCanonicalizer::canonicalize(2.0 ** -44));
            $this->assertSame('3', ini_get('serialize_precision'));
        } finally {
            ini_set('serialize_precision', $original);
        }
    }

    public function testInfinityIsRejectedFailClosed(): void
    {
        $this->expectException(CanonicalizationException::class);
        JcsCanonicalizer::canonicalize(INF);
    }

    public function testNaNIsRejectedFailClosed(): void
    {
        $this->expectException(CanonicalizationException::class);
        JcsCanonicalizer::canonicalize(NAN);
    }

    public function testLiteralsListsAndNestedObjectsAreCanonicalized(): void
    {
        $this->assertSame('true', JcsCanonicalizer::canonicalize(true));
        $this->assertSame('false', JcsCanonicalizer::canonicalize(false));
        $this->assertSame('null', JcsCanonicalizer::canonicalize(null));
        $this->assertSame('[2,3]', JcsCanonicalizer::canonicalize([2, 3]));
        $this->assertSame('[]', JcsCanonicalizer::canonicalize([]));
        $this->assertSame('{"a":2,"b":1}', JcsCanonicalizer::canonicalize(['b' => 1, 'a' => 2]));
        // 入れ子 object は再帰的に正準化される（member 名は UTF-16 code unit 順）
        $this->assertSame('{"b":{"c":[1,2],"d":4}}', JcsCanonicalizer::canonicalize(['b' => ['d' => 4, 'c' => [1, 2]]]));
    }

    public function testPhpJsonDecodeMakesEmptyObjectAmbiguousAndFailClosed(): void
    {
        // 既知の spec 実装Ambiguity（Issue 報告済み）: PHP は json_decode('{}') を [] にする。
        // canonicalize は [] を "[]" にする為、wire 上の `{}` payload は正準性照合で fail-closed となる。
        // deviate せず fail-closed を検証する（AGENTS §14）。
        $decoded = json_decode('{}', true);
        $this->assertSame('[]', JcsCanonicalizer::canonicalize($decoded));
    }
}
