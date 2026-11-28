<?php
namespace AirQualityInfo\Lib;
 
class GiosApi {

    const VALUE_MAPPING = array(
        'PM2.5' => 'pm25',
        'PM10'  => 'pm10',
    );

    const STATION_URL = 'https://api.gios.gov.pl/pjp-api/v1/rest/station/sensors/';

    const DATA_URL = 'https://api.gios.gov.pl/pjp-api/v1/rest/data/getData/';

    // How long to skip an endpoint that GIOS refused to serve. Manual
    // measurement endpoints always answer HTTP 400 (API-ERR-100003), as
    // their results are published weeks later via the archive API only.
    const UNAVAILABLE_TTL = 6 * 60 * 60;

    private $data = null;

    private $unavailableUntil = array();

    public function getRecord($sensorId) {
        $ctx = $this->createContext();
        $parser = new \JsonCollectionParser\Parser();
        $endpointIds = array();

        $remoteStream = @fopen(GiosApi::STATION_URL . $sensorId . '?size=500', 'r', false, $ctx);
        if ($remoteStream === false) {
            throw new \Exception("Can't read the GIOS station $sensorId");
        }
        $parser->parse($remoteStream, function (array $endpoint) use (&$endpointIds) {
            foreach($endpoint["Lista stanowisk pomiarowych dla podanej stacji"] as $v) {
                $code = $v['Wskaźnik - kod'];
                if(isset(GiosApi::VALUE_MAPPING[$code])) {
                    // a station may have several endpoints for the same
                    // pollutant (e.g. automatic and manual), keep all of them
                    $endpointIds[GiosApi::VALUE_MAPPING[$code]][] = $v['Identyfikator stanowiska'];
                }
            }
        });

        $record = array();
        foreach ($endpointIds as $key => $candidates) {
            foreach ($candidates as $endpointId) {
                if ($this->readEndpoint($parser, $ctx, $endpointId, $key, $record)) {
                    break;
                }
            }
        }
        return $record;
    }

    private function readEndpoint($parser, $ctx, $endpointId, $key, &$record) {
        if (isset($this->unavailableUntil[$endpointId]) && $this->unavailableUntil[$endpointId] > time()) {
            return false;
        }
        $remoteStream = @fopen(GiosApi::DATA_URL . $endpointId, 'r', false, $ctx);
        if ($remoteStream === false) {
            $this->unavailableUntil[$endpointId] = time() + GiosApi::UNAVAILABLE_TTL;
            return false;
        }
        unset($this->unavailableUntil[$endpointId]);
        $parser->parse($remoteStream, function ($data) use (&$record, $key) {
            foreach ($data['Lista danych pomiarowych'] as $v) {
                if ($v['Wartość'] !== null) {
                    $parsed = \DateTime::createFromFormat('Y-m-d H:i:s', $v['Data'], new \DateTimeZone('Europe/Warsaw'));
                    if ($parsed !== false) {
                        $record['timestamp'] = $parsed->getTimestamp();
                    }
                    $record[$key] = $v['Wartość'];
                    break;
                }
            }
        });
        return isset($record[$key]);
    }

    private function createContext() {
        $opts = array("ssl" => array(
            "verify_peer"=>false,
            "verify_peer_name"=>false,
        ));
        return stream_context_create($opts);
    }
}

?>
