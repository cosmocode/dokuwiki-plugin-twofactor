<?php

namespace dokuwiki\plugin\twofactor;

/**
 * Time-based one-time passwords (TOTP) as used by Google Authenticator and similar apps
 *
 * Adopted for twofactor DokuWiki Plugin
 *
 * @author Michael Kliewe
 * @copyright 2012 Michael Kliewe
 * @license http://www.opensource.org/licenses/bsd-license.php BSD License
 *
 * @link http://www.phpgangsta.de/
 * @link https://github.com/PHPGangsta/GoogleAuthenticator
 */
class TOTP
{
    /**
     * Number of digits in a code
     */
    public const CODE_LENGTH = 6;

    /**
     * Create a new random secret
     *
     * @param int $secretLength number of base32 characters, 16 to 128
     *
     * @return string the base32 encoded secret
     * @throws \Exception when the length is out of range
     */
    public function createSecret($secretLength = 16)
    {
        $validChars = $this->getBase32LookupTable();

        // Valid secret lengths are 80 to 640 bits
        if ($secretLength < 16 || $secretLength > 128) {
            throw new \Exception('Bad secret length');
        }
        $secret = '';
        $rnd = random_bytes($secretLength);
        for ($i = 0; $i < $secretLength; ++$i) {
            $secret .= $validChars[ord($rnd[$i]) & 31];
        }

        return $secret;
    }

    /**
     * Calculate the code for a secret and a time slice
     *
     * @param string   $secret
     * @param int|null $timeSlice 30 second time slice, null for the current one
     *
     * @return string the code with CODE_LENGTH digits
     */
    public function getCode($secret, $timeSlice = null)
    {
        if ($timeSlice === null) {
            $timeSlice = floor(time() / 30);
        }

        $secretkey = $this->base32Decode($secret);

        // 64 bit big endian counter
        $time = chr(0) . chr(0) . chr(0) . chr(0) . pack('N*', $timeSlice);
        $hm = hash_hmac('SHA1', $time, $secretkey, true);

        // dynamic truncation as defined in RFC 4226
        $offset = ord(substr($hm, -1)) & 0x0F;
        $hashpart = substr($hm, $offset, 4);
        $value = unpack('N', $hashpart);
        $value = $value[1];
        $value &= 0x7FFFFFFF;

        $modulo = 10 ** self::CODE_LENGTH;

        return str_pad($value % $modulo, self::CODE_LENGTH, '0', STR_PAD_LEFT);
    }

    /**
     * Check a code against the time slices around the current time
     *
     * @param string   $secret
     * @param string   $code
     * @param int      $discrepancy      number of accepted time slices before and after the current one
     * @param int      $minTimeSlice     codes from earlier time slices are rejected
     *
     * @return int|false the matched time slice or false if the code is not correct
     */
    public function verifyCode($secret, $code, $discrepancy = 1, $minTimeSlice = 0)
    {
        $currentTimeSlice = (int)floor(time() / 30);

        if (strlen($code) != self::CODE_LENGTH) {
            return false;
        }

        for ($i = -$discrepancy; $i <= $discrepancy; ++$i) {
            $timeSlice = $currentTimeSlice + $i;
            if ($timeSlice < $minTimeSlice) {
                continue;
            }
            $calculatedCode = $this->getCode($secret, $timeSlice);
            if (hash_equals($calculatedCode, $code)) {
                return $timeSlice;
            }
        }

        return false;
    }

    /**
     * Decode a base32 string
     *
     * @param string $secret
     *
     * @return string|false the binary string or false if the input is not valid base32
     */
    protected function base32Decode($secret)
    {
        if (empty($secret)) {
            return '';
        }

        $base32chars = $this->getBase32LookupTable();
        $base32charsFlipped = array_flip($base32chars);

        $paddingCharCount = substr_count($secret, $base32chars[32]);
        $allowedValues = [6, 4, 3, 1, 0];
        if (!in_array($paddingCharCount, $allowedValues, true)) {
            return false;
        }
        for ($i = 0; $i < 4; ++$i) {
            if (
                $paddingCharCount == $allowedValues[$i] &&
                substr($secret, -($allowedValues[$i])) != str_repeat($base32chars[32], $allowedValues[$i])
            ) {
                return false;
            }
        }
        $secret = str_replace('=', '', $secret);
        $secret = str_split($secret);

        $binaryString = '';
        $counter = count($secret);
        for ($i = 0; $i < $counter; $i += 8) {
            $x = '';
            if (!in_array($secret[$i], $base32chars)) {
                return false;
            }
            for ($j = 0; $j < 8; ++$j) {
                $x .= str_pad(base_convert(@$base32charsFlipped[@$secret[$i + $j]], 10, 2), 5, '0', STR_PAD_LEFT);
            }
            $eightBits = str_split($x, 8);
            for ($z = 0; $z < count($eightBits); ++$z) {
                $binaryString .= (($y = chr(base_convert($eightBits[$z], 2, 10))) || ord($y) == 48) ? $y : '';
            }
        }

        return $binaryString;
    }

    /**
     * Get the 32 characters of the base32 alphabet and the padding character
     *
     * @return string[]
     */
    protected function getBase32LookupTable()
    {
        return [
            'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', //  7
            'I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', // 15
            'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', // 23
            'Y', 'Z', '2', '3', '4', '5', '6', '7', // 31
            '=',  // padding char
        ];
    }
}
