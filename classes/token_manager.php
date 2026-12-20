<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Token manager for quizaccess_sanad_lockdown.
 *
 * Issues and validates HMAC-SHA256 session tokens for the Sanad Secure Browser.
 * Each token encodes: userid, quizid, deviceid, and a creation timestamp,
 * then signs the payload with a per-site secret. Tokens are also stored in
 * the database so they can be invalidated server-side.
 *
 * @package   quizaccess_sanad_lockdown
 * @copyright 2026 Mahmoud Salem <eng.feda@gmail.com>
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace quizaccess_sanad_lockdown;

/**
 * Manages the creation and validation of secure session tokens.
 */
class token_manager {
    /** @var string HTTP header name sent by the Sanad Secure Browser app. */
    const HEADER_TOKEN = 'HTTP_X_SANAD_SECURE_TOKEN';

    /** @var string HTTP header name for the device fingerprint. */
    const HEADER_DEVICE = 'HTTP_X_SANAD_DEVICE_ID';

    /** @var string HTTP header that identifies the app (not secret, just an identifier). */
    const HEADER_APP_ID = 'HTTP_X_SANAD_APP';

    /** @var string Expected value for the app identifier header. */
    const EXPECTED_APP_ID = 'sanad-secure-browser-v1';

    /**
     * Issue a new signed session token for a user+quiz combination.
     *
     * Creates a database record and returns the raw token string to embed in the QR.
     *
     * @param int    $quizid   The quiz ID.
     * @param int    $userid   The user ID.
     * @param string $deviceid Device fingerprint from the app (may be empty for QR pre-generation).
     * @param int    $expiry   Seconds until expiry (from quiz settings).
     * @return string The raw token string.
     */
    public static function issue(int $quizid, int $userid, string $deviceid, int $expiry): string {
        global $DB, $CFG;

        // Build signed payload: base64url(json) + "." + hmac.
        $now = time();
        $payload = [
            'q' => $quizid,
            'u' => $userid,
            't' => $now,
        ];
        $payloadb64 = self::base64url_encode(json_encode($payload));
        $secret = self::get_site_secret();
        $signature = self::base64url_encode(hash_hmac('sha256', $payloadb64, $secret, true));
        $token = $payloadb64 . '.' . $signature;

        // Delete any existing unexpired sessions for this user+quiz.
        $DB->delete_records('quizaccess_sanad_lockdown_se', [
            'quizid' => $quizid,
            'userid' => $userid,
        ]);

        // Store in DB.
        $record = new \stdClass();
        $record->quizid = $quizid;
        $record->userid = $userid;
        $record->token = $token;
        $record->deviceid = $deviceid;
        $record->timecreated = $now;
        $record->timeexpires = $now + $expiry;
        $DB->insert_record('quizaccess_sanad_lockdown_se', $record);

        return $token;
    }

    /**
     * Validate an incoming token from the Sanad Secure Browser HTTP headers or Session query.
     *
     * @param int $quizid Expected quiz ID.
     * @param int $userid Expected user ID.
     * @return bool True if the token is valid and not expired.
     */
    public static function validate_from_request(int $quizid, int $userid): bool {
        // 1. First verify if it's the Sanad app (via header OR user-agent fallback)
        if (!self::is_sanad_browser_request()) {
            return false;
        }

        // 2. Extract token from header or fallback to query parameter or active DB session
        $token = $_SERVER[self::HEADER_TOKEN] ?? '';
        if (empty($token)) {
            // Fallback for page loads/POSTs where custom headers are lost: read from URL query parameters.
            $token = optional_param('sanadtoken', '', PARAM_NOTAGS);
        }

        if (empty($token)) {
            global $DB;
            $session = $DB->get_record_select(
                'quizaccess_sanad_lockdown_se',
                'quizid = :quizid AND userid = :userid AND timeexpires > :now',
                ['quizid' => $quizid, 'userid' => $userid, 'now' => time()],
                'token',
                IGNORE_MULTIPLE
            );
            if ($session) {
                $token = $session->token;
            }
        }

        if (empty($token)) {
            return false;
        }

        return self::validate($quizid, $userid, $token);
    }

    /**
     * Validate a specific token string against the database and bind/verify the device ID.
     *
     * @param int    $quizid Expected quiz ID.
     * @param int    $userid Expected user ID.
     * @param string $token  The raw token to validate.
     * @return bool True if valid and not expired.
     */
    public static function validate(int $quizid, int $userid, string $token): bool {
        global $DB;

        if (empty($token)) {
            return false;
        }

        // Verify HMAC signature and embedded quiz binding before the DB lookup.
        if (!self::verify_token_signature($token, $quizid)) {
            return false;
        }

        // Find the session record by token and quizid.
        $record = $DB->get_record('quizaccess_sanad_lockdown_se', [
            'token'  => $token,
            'quizid' => $quizid,
        ]);

        if (!$record) {
            return false;
        }

        // If the token was not issued for this student, check if it was issued for a teacher/admin.
        $isteachertoken = false;
        if ((int) $record->userid !== (int) $userid) {
            $cm = get_coursemodule_from_instance('quiz', $quizid);
            if (!$cm) {
                return false;
            }
            $context = \context_module::instance($cm->id);
            // Check if the token creator has teacher capabilities (mod/quiz:preview or mod/quiz:viewreports).
            if (
                !has_capability('mod/quiz:preview', $context, $record->userid) &&
                !has_capability('mod/quiz:viewreports', $context, $record->userid)
            ) {
                return false;
            }
            $isteachertoken = true;
        }

        if (time() > $record->timeexpires) {
            // Token has expired — clean up.
            $DB->delete_records('quizaccess_sanad_lockdown_se', ['id' => $record->id]);
            return false;
        }

        // Get the device ID from the request headers.
        $requestdeviceid = $_SERVER[self::HEADER_DEVICE] ?? '';

        if ($isteachertoken) {
            // If it is a teacher token, we do NOT bind or check the device ID on the teacher's session record.
            // Instead, we ensure the student has their own session record in the database.
            $studentsession = $DB->get_record('quizaccess_sanad_lockdown_se', [
                'quizid' => $quizid,
                'userid' => $userid,
            ]);
            if ($studentsession && time() > $studentsession->timeexpires) {
                $DB->delete_records('quizaccess_sanad_lockdown_se', ['id' => $studentsession->id]);
                $studentsession = null;
            }
            if (!$studentsession) {
                // Issue a new session/token for the student.
                $settings = $DB->get_record('quizaccess_sanad_lockdown', ['quizid' => $quizid]);
                $expiry = $settings ? (int)$settings->tokenexpiry : 1800;
                self::issue($quizid, $userid, $requestdeviceid, $expiry);
            } else {
                // If student session exists but deviceid is not set yet, bind it.
                if (empty($studentsession->deviceid) && !empty($requestdeviceid)) {
                    $studentsession->deviceid = $requestdeviceid;
                    $DB->update_record('quizaccess_sanad_lockdown_se', $studentsession);
                }
            }
        } else {
            // If the session record has no device ID bound yet, bind the current request device ID.
            if (empty($record->deviceid) && !empty($requestdeviceid)) {
                $record->deviceid = $requestdeviceid;
                $DB->update_record('quizaccess_sanad_lockdown_se', $record);
            } else if (!empty($record->deviceid) && $record->deviceid !== $requestdeviceid) {
                // Device binding is mandatory: a missing or mismatched device is denied.
                violation_logger::log(
                    $quizid,
                    $userid,
                    violation_logger::TYPE_DEVICE_MISMATCH,
                    $requestdeviceid,
                    ['bound_device' => $record->deviceid]
                );
                return false;
            }
        }

        return true;
    }

    /**
     * Verify a token's HMAC-SHA256 signature and embedded quiz binding.
     *
     * @param string $token Raw token (payload base64url + "." + signature base64url).
     * @param int $quizid Expected quiz ID embedded in the payload.
     * @return bool True if the signature is valid and bound to this quiz.
     */
    public static function verify_token_signature(string $token, int $quizid): bool {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return false;
        }
        [$payloadb64, $sig] = $parts;
        $secret = self::get_site_secret();
        $expected = self::base64url_encode(hash_hmac('sha256', $payloadb64, $secret, true));
        if (!hash_equals($expected, $sig)) {
            return false;
        }
        $payload = json_decode(self::base64url_decode($payloadb64), true);
        if (!is_array($payload) || !isset($payload['q']) || (int)$payload['q'] !== $quizid) {
            return false;
        }
        return true;
    }

    /**
     * Check whether the current HTTP request originates from the Sanad Secure Browser.
     *
     * Supports both custom App ID headers and the User-Agent fallback.
     *
     * @return bool True if the request has the Sanad app identifier.
     */
    public static function is_sanad_browser_request(): bool {
        // Check header first.
        $appid = $_SERVER[self::HEADER_APP_ID] ?? '';
        if ($appid === self::EXPECTED_APP_ID) {
            return true;
        }

        // Fallback: check User-Agent string (reliable across all GET/POST requests inside the WebView).
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
        if (strpos($ua, 'SanadSecureBrowser') !== false) {
            return true;
        }

        return false;
    }

    /**
     * Revoke all active sessions for a user+quiz combination.
     *
     * @param int $quizid The quiz ID.
     * @param int $userid The user ID.
     */
    public static function revoke(int $quizid, int $userid): void {
        global $DB;
        $DB->delete_records('quizaccess_sanad_lockdown_se', [
            'quizid' => $quizid,
            'userid' => $userid,
        ]);
    }

    /**
     * Build the payload URL that gets embedded in the QR code.
     *
     * The URL points to the Moodle quiz entry page with the token as a query
     * parameter. When the Sanad app loads this URL it will also inject the token
     * as an HTTP header on every subsequent request.
     *
     * @param int    $quizid  The quiz ID.
     * @param int    $cmid    The course-module ID (for the quiz URL).
     * @param string $token   The session token.
     * @return string Absolute URL.
     */
    public static function build_launch_url(int $quizid, int $cmid, string $token): string {
        $url = new \moodle_url('/mod/quiz/view.php', [
            'id'          => $cmid,
            'sanadtoken'  => $token,
            'sanadlaunch' => 1,
        ]);
        return $url->out(false);
    }

    /**
     * Get the short code for a given session token.
     * Generates a secure, human-readable format like "ID-XXXX" (e.g. "125-A8C9").
     *
     * @param string $token The session token.
     * @return string The short code, or empty string on failure.
     */
    public static function get_short_code(string $token): string {
        global $DB;
        $record = $DB->get_record('quizaccess_sanad_lockdown_se', ['token' => $token], 'id');
        if (!$record) {
            return '';
        }
        $secret = self::get_site_secret();
        // 8 hex chars (~4 billion combinations) for new sessions.
        $sig = strtoupper(substr(hash_hmac('sha256', $record->id, $secret), 0, 8));
        return $record->id . '-' . $sig;
    }

    /**
     * Verify a short code and return the corresponding session record if valid.
     *
     * Accepts both the current 8-hex-char signatures and the legacy 4-hex-char
     * ones so codes already printed/scanned keep working until they expire.
     *
     * @param string $code The input short code (e.g. "125-A8C9" or "125A8C90D1B2").
     * @return \stdClass|null The session record object, or null if invalid/expired.
     */
    public static function verify_short_code(string $code): ?\stdClass {
        global $DB;
        $parts = explode('-', $code);
        if (count($parts) !== 2) {
            return null;
        }
        $id = (int)$parts[0];
        $sig = strtoupper(trim($parts[1]));

        $secret = self::get_site_secret();
        $fullsig = strtoupper(hash_hmac('sha256', $id, $secret));

        // Current 8-char signatures and legacy 4-char ones are both honoured.
        if ($sig !== substr($fullsig, 0, 8) && $sig !== substr($fullsig, 0, 4)) {
            return null;
        }

        $record = $DB->get_record('quizaccess_sanad_lockdown_se', ['id' => $id]);
        return $record ?: null;
    }

    /**
     * Return a site-specific HMAC secret derived from Moodle's password salt.
     *
     * @return string 32-byte secret.
     */
    private static function get_site_secret(): string {
        global $CFG;
        // Use Moodle's own secret as the base material.
        $base = isset($CFG->passwordsaltmain) ? $CFG->passwordsaltmain : $CFG->wwwroot;
        return substr(hash('sha256', $base . 'quizaccess_sanad_lockdown'), 0, 32);
    }

    /**
     * URL-safe base64 encoding (no padding).
     *
     * @param string $data Raw bytes to encode.
     * @return string URL-safe base64 string.
     */
    private static function base64url_encode(string $data): string {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * URL-safe base64 decoding (restores padding).
     *
     * @param string $data URL-safe base64 string.
     * @return string Raw bytes.
     */
    private static function base64url_decode(string $data): string {
        $padded = strtr($data, '-_', '+/');
        $padlen = (4 - strlen($padded) % 4) % 4;
        return (string)base64_decode($padded . str_repeat('=', $padlen), true);
    }
}
