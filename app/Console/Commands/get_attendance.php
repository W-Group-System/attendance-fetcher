<?php

namespace App\Console\Commands;
use App\AttPunch;
use Rats\Zkteco\Lib\ZKTeco;
use Illuminate\Console\Command;

class get_attendance extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'command:get_attendance';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        ini_set('memory_limit', '-1');
        info("START Get Attendance");

        $address     = explode(',', config('app.address'));
        $name        = config('app.name');
        $system      = config('app.system');
        $twoMonthsAgo = date('Y-m-d 00:00:00', strtotime('-2 months'));
        $fallback    = date('Y-m-d 00:00:00', strtotime('2024-07-01'));
        $client      = new \GuzzleHttp\Client();

        foreach ($address as $add) {
            $zk = new ZKTeco($add);
            $zk->connect();

            $lastResponse = json_decode($client->get($system . "/get-last-id/" . $add)->getBody());
            $cutoff = $lastResponse->id ?: $fallback;

            // Single pass: sanitize id, bucket into toSend and oldRecords
            $toSend     = [];
            $oldRecords = [];
            foreach ($zk->getAttendance() as $att) {
                $att['id'] = preg_replace('/[^\x20-\x7E]/', '', $att['id']);

                if ($att['timestamp'] < $twoMonthsAgo) {
                    $oldRecords[] = $att;
                }

                if (count($toSend) < 200 && $att['timestamp'] >= $cutoff) {
                    $toSend[] = $att;
                }
            }

            $client->request('POST', $system . "/save-attendance", [
                'headers' => [
                    'Accept'       => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'json' => [
                    'data'       => $toSend,
                    'location'   => $name,
                    'ip_address' => $add,
                ],
            ]);

            if (!empty($oldRecords)) {
                info("Clearing old attendance logs from device " . $add);

                $logPath = storage_path('logs/deleted_attendance_' . str_replace('.', '_', $add) . '_' . date('Y-m-d') . '.txt');
                $lines = [
                    "Deleted Attendance Log - Device: {$add} - Cleared on: " . date('Y-m-d H:i:s'),
                    str_repeat('-', 60),
                ];
                foreach ($oldRecords as $rec) {
                    $lines[] = implode(' | ', [
                        'UID: '       . $rec['uid'],
                        'ID: '        . $rec['id'],
                        'State: '     . $rec['state'],
                        'Timestamp: ' . $rec['timestamp'],
                        'Type: '      . $rec['type'],
                    ]);
                }
                $lines[] = str_repeat('-', 60);
                $lines[] = 'Total deleted: ' . count($oldRecords);
                file_put_contents($logPath, implode(PHP_EOL, $lines) . PHP_EOL, FILE_APPEND);

                $zk->clearAttendance();
            }

            $zk->disconnect();
        }

        info("End Get Attendance");
        return "success";
    }
}
