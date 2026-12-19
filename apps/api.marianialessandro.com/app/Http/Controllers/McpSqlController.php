<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use PDO;
use PDOException;

class McpSqlController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $input = $request->validate(['sql' => ['required', 'string', 'max:32768'], 'row_limit' => ['sometimes', 'integer', 'min:1', 'max:500']]);
        $sql = $input['sql'];
        abort_unless(preg_match('/\A\s*(SELECT|WITH|INSERT|UPDATE|DELETE)\b/i', $sql), 422, 'Only SELECT, INSERT, UPDATE and DELETE are allowed.');

        $settings = config('mcp_sql');
        abort_unless(extension_loaded('pdo_mysql') && $settings['username'] && $settings['password'] && preg_match('/\A[A-Za-z0-9_]+\z/', (string) $settings['database']), 503, 'SQL access is not configured.');

        $database = $settings['database'];
        $multi = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_MULTI_STATEMENTS : PDO::MYSQL_ATTR_MULTI_STATEMENTS;
        $buffer = class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY;
        try {
            $pdo = new PDO("mysql:host={$settings['host']};port={$settings['port']};dbname={$database};charset=utf8mb4", $settings['username'], $settings['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_STRINGIFY_FETCHES => true, $multi => false, $buffer => false]);
            $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException) {
            abort(503, 'SQL connection unavailable.');
        }
        abort_unless($this->hasDataPrivilegesOnly($grants, $database), 503, 'SQL account must have database-level data privileges only.');

        try {
            $statement = $pdo->prepare($sql);
            $statement->execute();
            if ($statement->columnCount() === 0) {
                return response()->json(['affected_rows' => $statement->rowCount()], headers: ['Cache-Control' => 'no-store']);
            }

            $columns = [];
            for ($column = 0; $column < $statement->columnCount(); $column++) {
                $columns[] = $statement->getColumnMeta($column)['name'];
            }

            $rows = [];
            $budget = 262144 - strlen(json_encode($columns, JSON_INVALID_UTF8_SUBSTITUTE));
            $rowLimit = $input['row_limit'] ?? 200;
            $truncated = false;
            while (($row = $statement->fetch(PDO::FETCH_NUM)) !== false) {
                $row = array_map(fn ($value) => is_string($value) && !preg_match('//u', $value) ? ['base64' => base64_encode($value)] : $value, $row);
                $budget -= strlen(json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE)) + 1;
                if (count($rows) >= $rowLimit || $budget < 0) {
                    $truncated = true;
                    break;
                }
                $rows[] = $row;
            }
            return response()->json(['columns' => $columns, 'rows' => $rows, 'truncated' => $truncated], headers: ['Cache-Control' => 'no-store'], options: JSON_INVALID_UTF8_SUBSTITUTE);
        } catch (PDOException $error) {
            $code = $error->errorInfo[1] ?? null;
            abort(422, 'MySQL rejected the statement'.(is_int($code) ? " (code {$code})." : '.'));
        }
    }

    private function hasDataPrivilegesOnly(array $grants, string $database): bool
    {
        $hasDataGrant = false;
        foreach ($grants as $grant) {
            if (preg_match('/\AGRANT USAGE ON \*\.\* TO (?!.* WITH GRANT OPTION\z).+\z/i', $grant)) {
                continue;
            }
            if (!preg_match('/\AGRANT ([A-Z, ]+) ON `([A-Za-z0-9_\\\\]+)`\.\* TO (?!.* WITH GRANT OPTION\z).+\z/i', $grant, $match)) {
                return false;
            }
            if (str_replace('\\_', '_', $match[2]) !== $database || array_diff(preg_split('/,\s*/', strtoupper($match[1])), ['SELECT', 'INSERT', 'UPDATE', 'DELETE'])) {
                return false;
            }
            $hasDataGrant = true;
        }
        return $hasDataGrant;
    }
}
