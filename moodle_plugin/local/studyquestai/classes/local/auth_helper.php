<?php
/**
 * Authentication and capability helper for StudyQuest AI endpoints.
 *
 * Replaces raw token existence checks with full Moodle authentication
 * (valid unexpired token on enabled service + active user + IP check, or
 * active logged-in Moodle session with sesskey verification on mutations)
 * and course/module capability checks.
 *
 * @package    local_studyquestai
 */

namespace local_studyquestai\local;

defined('MOODLE_INTERNAL') || die();

class auth_helper {

    /**
     * Extract bearer/JSON/param WS token from the incoming request.
     *
     * @param array $data Decoded JSON request payload (optional).
     * @return string
     */
    public static function extract_token(array $data = []): string {
        if (!empty($data['token']) && is_string($data['token'])) {
            return trim($data['token']);
        }

        $header_candidates = [
            $_SERVER['HTTP_AUTHORIZATION'] ?? '',
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '',
        ];
        $sq_token_header = $_SERVER['HTTP_X_STUDYQUEST_TOKEN'] ?? '';

        if (function_exists('getallheaders')) {
            $hdrs = getallheaders();
        } elseif (function_exists('apache_request_headers')) {
            $hdrs = apache_request_headers();
        } else {
            $hdrs = [];
        }
        if (is_array($hdrs)) {
            foreach ($hdrs as $k => $v) {
                $lk = strtolower((string)$k);
                if ($lk === 'authorization' && is_string($v)) {
                    $header_candidates[] = $v;
                } elseif ($lk === 'x-studyquest-token' && is_string($v) && $sq_token_header === '') {
                    $sq_token_header = $v;
                }
            }
        }

        foreach ($header_candidates as $authheader) {
            if (is_string($authheader) && stripos($authheader, 'Bearer ') === 0) {
                $tok = trim(substr($authheader, 7));
                if ($tok !== '') {
                    return $tok;
                }
            }
        }
        if (is_string($sq_token_header) && trim($sq_token_header) !== '') {
            return trim($sq_token_header);
        }
        if (!empty($_GET['token']) && is_string($_GET['token'])) {
            return trim($_GET['token']);
        }
        if (!empty($_POST['token']) && is_string($_POST['token'])) {
            return trim($_POST['token']);
        }
        return '';
    }

    /**
     * Authenticate caller via Moodle session or valid Moodle WS token, and
     * enforce required course capabilities.
     *
     * @param int   $course_id        Course ID to authorize against.
     * @param array $data             Decoded JSON body (optional).
     * @param array $required_caps    Capabilities required in course context.
     * @param bool  $require_sesskey  Require sesskey when authenticating via browser session.
     * @return \stdClass {userid, user, course, coursecontext, auth_mode, can_view_answers}
     * @throws \moodle_exception|\RuntimeException On 401/403/400 failure.
     */
    public static function authenticate_request(
        int $course_id,
        array $data = [],
        array $required_caps = ['local/studyquestai:viewquestionbank'],
        bool $require_sesskey = true
    ): \stdClass {
        global $DB, $USER;

        if ($course_id <= 0) {
            throw new \InvalidArgumentException('Valid course_id is required', 400);
        }

        $course = $DB->get_record('course', ['id' => $course_id]);
        if (!$course) {
            throw new \InvalidArgumentException("Course id=$course_id not found", 404);
        }
        $coursecontext = \context_course::instance($course->id);

        $token_val = self::extract_token($data);
        $auth_mode = 'session';
        $authed_user = null;

        if ($token_val !== '') {
            // Token authentication path (backend service -> Moodle)
            $sql = "SELECT et.id, et.userid, et.validuntil, et.iprestriction,
                           es.id AS serviceid, es.enabled AS serviceenabled
                      FROM {external_tokens} et
                      JOIN {external_services} es ON es.id = et.externalserviceid
                     WHERE et.token = :token";
            $tok = $DB->get_record_sql($sql, ['token' => $token_val]);

            if (!$tok) {
                throw new \RuntimeException('Unauthorized: invalid authentication token', 401);
            }
            if ((int)$tok->serviceenabled !== 1) {
                throw new \RuntimeException('Unauthorized: web service is disabled', 401);
            }
            if (!empty($tok->validuntil) && (int)$tok->validuntil <= time()) {
                throw new \RuntimeException('Unauthorized: authentication token expired', 401);
            }
            if (!empty($tok->iprestriction)) {
                $remoteip = getremoteaddr();
                if (!address_in_subnet($remoteip, $tok->iprestriction)) {
                    throw new \RuntimeException('Forbidden: IP address not permitted for token', 403);
                }
            }

            $user = $DB->get_record('user', [
                'id' => $tok->userid,
                'deleted' => 0,
                'suspended' => 0,
                'confirmed' => 1,
            ]);
            if (!$user || isguestuser($user)) {
                throw new \RuntimeException('Unauthorized: inactive or guest token user', 401);
            }

            // Establish authenticated Moodle user for capability checks and ownership tracking.
            \core\session\manager::set_user($user);
            $USER = $user;
            $authed_user = $user;
            $auth_mode = 'token';

            // Verify user is enrolled or site admin / course manager.
            if (!is_siteadmin($user->id) && !is_enrolled($coursecontext, $user->id, '', true)) {
                if (!has_capability('moodle/course:view', $coursecontext, $user->id)) {
                    throw new \RuntimeException('Forbidden: user lacks course access', 403);
                }
            }
        } else {
            // Interactive Moodle browser session path
            if (!isloggedin() || isguestuser()) {
                throw new \RuntimeException('Unauthorized: Moodle login or valid token required', 401);
            }
            if ($require_sesskey) {
                $sesskey = $data['sesskey']
                    ?? ($_SERVER['HTTP_X_MOODLE_SESSKEY'] ?? ($_REQUEST['sesskey'] ?? null));
                if (empty($sesskey) || !confirm_sesskey($sesskey)) {
                    throw new \RuntimeException('Forbidden: invalid or missing sesskey', 403);
                }
            }
            if (!is_siteadmin($USER->id)
                && !is_enrolled($coursecontext, $USER->id, '', true)
                && !has_capability('moodle/course:view', $coursecontext, $USER->id)
            ) {
                throw new \RuntimeException('Forbidden: user is not enrolled in course', 403);
            }
            $authed_user = $USER;
        }

        // Enforce every requested capability on the course context.
        foreach ($required_caps as $cap) {
            if (!has_capability($cap, $coursecontext, $authed_user->id)) {
                throw new \RuntimeException("Forbidden: missing capability '$cap'", 403);
            }
        }

        // Determine whether this authenticated principal may receive answer keys.
        $can_view_answers = is_siteadmin($authed_user->id)
            || has_capability('local/studyquestai:viewanswers', $coursecontext, $authed_user->id)
            || has_capability('moodle/course:manageactivities', $coursecontext, $authed_user->id);

        return (object)[
            'userid'           => (int)$authed_user->id,
            'user'             => $authed_user,
            'course'           => $course,
            'coursecontext'    => $coursecontext,
            'auth_mode'        => $auth_mode,
            'can_view_answers' => $can_view_answers,
        ];
    }

    /**
     * Send structured JSON error response with appropriate HTTP status code.
     *
     * @param \Throwable $e
     * @return void
     */
    public static function send_error(\Throwable $e): void {
        $code = (int)$e->getCode();
        if (!in_array($code, [400, 401, 403, 404, 409, 422, 500], true)) {
            $msg = strtolower($e->getMessage());
            if (strpos($msg, 'unauthorized') !== false || strpos($msg, 'token') !== false) {
                $code = 401;
            } else if (strpos($msg, 'forbidden') !== false || strpos($msg, 'capability') !== false) {
                $code = 403;
            } else if (strpos($msg, 'not found') !== false) {
                $code = 404;
            } else {
                $code = 400;
            }
        }
        http_response_code($code);
        echo json_encode([
            'status' => 'error',
            'error'  => $e->getMessage(),
            'code'   => $code,
        ]);
    }
}
