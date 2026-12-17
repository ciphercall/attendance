<?php

namespace App\Services\Hikvision;

class HikvisionCommandBuilder
{
    /**
     * Create-or-replace via SetUp. Kept for callers that still use it, but the
     * rename path prefers record() + modify(), because SetUp is documented as
     * "creates the person or replaces it entirely; not every firmware has it".
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function userSetUp(string $employeeNo, string $name, array $extra = []): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/UserInfo/SetUp?format=json', [
            'UserInfo' => $this->userInfo($employeeNo, $name, $extra),
        ]);
    }

    /**
     * Create. Fails with statusCode 6 / employeeNoAlreadyExist when the person
     * is already on the terminal, which is the signal to fall back to modify().
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function userRecord(string $employeeNo, string $name, array $extra = []): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/UserInfo/Record?format=json', [
            'UserInfo' => $this->userInfo($employeeNo, $name, $extra),
        ]);
    }

    /**
     * Update an existing person. Omitted fields are kept by the device.
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function userModify(string $employeeNo, string $name, array $extra = []): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/UserInfo/Modify?format=json', [
            'UserInfo' => $this->userInfo($employeeNo, $name, $extra),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function userInfo(string $employeeNo, string $name, array $extra = []): array
    {
        return array_filter([
            'employeeNo' => $employeeNo,
            'name' => $name,
            'userType' => 'normal',
            'password' => $extra['password'] ?? null,
            'Valid' => [
                'enable' => true,
                'beginTime' => '2020-01-01T00:00:00',
                'endTime' => '2037-12-31T23:59:59',
                'timeType' => 'local',
            ],
            'doorRight' => '1',
            'RightPlan' => [
                ['doorNo' => 1, 'planTemplateNo' => '1'],
            ],
        ], static fn ($value) => $value !== null);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function userDelete(string $employeeNo): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/UserInfo/Delete?format=json', [
            'UserInfoDelCond' => [
                'EmployeeNoList' => [
                    ['employeeNo' => $employeeNo],
                ],
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function cardSetUp(string $employeeNo, string $cardNo): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/CardInfo/SetUp?format=json', [
            'CardInfo' => [
                'employeeNo' => $employeeNo,
                'cardNo' => $cardNo,
                'cardType' => 'normalCard',
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function cardDelete(string $cardNo): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/CardInfo/Delete?format=json', [
            'CardInfoDelCond' => [
                'CardNoList' => [
                    ['cardNo' => $cardNo],
                ],
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function fingerprintSetUp(string $employeeNo, int $fingerId, string $base64Template): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/FingerPrint/SetUp?format=json', [
            'FingerPrintCfg' => [
                'employeeNo' => $employeeNo,
                'enableCardReader' => [1],
                'fingerPrintID' => max(1, $fingerId),
                'deleteFingerPrint' => false,
                'fingerType' => 'normalFP',
                'fingerData' => $base64Template,
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function fingerprintDelete(string $employeeNo, int $fingerId): array
    {
        return $this->jsonCommand('PUT', '/ISAPI/AccessControl/FingerPrint/Delete?format=json', [
            'FingerPrintDelete' => [
                'mode' => 'byEmployeeNo',
                'EmployeeNoDetail' => [
                    'employeeNo' => $employeeNo,
                    'enableCardReader' => [1],
                    'fingerPrintID' => [max(1, $fingerId)],
                ],
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function fingerprintUpload(string $employeeNo, int $fingerId = 1): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/FingerPrintUpload?format=json', [
            'FingerPrintCond' => [
                'searchID' => (string) now()->timestamp,
                'employeeNo' => $employeeNo,
                'fingerPrintID' => max(1, $fingerId),
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function faceSetUp(string $employeeNo, string $base64Jpeg): array
    {
        return $this->faceUpload('FaceDataRecord', 'PUT /ISAPI/Intelligent/FDLib/FDSetUp?format=json', $employeeNo, $base64Jpeg);
    }

    /**
     * Replace an existing face. Uploading a second face for an FPID that already
     * has one fails with `deviceUserAlreadyExistFace`, so this is the path for a
     * re-harvested or renamed-enrolment push.
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function faceModify(string $employeeNo, string $base64Jpeg): array
    {
        return $this->faceUpload(
            'FaceDataModify',
            'PUT /ISAPI/Intelligent/FDLib/FDModify?format=json&FDID=1&faceLibType=blackFD&FPID='.rawurlencode($employeeNo),
            $employeeNo,
            $base64Jpeg
        );
    }

    /**
     * Shared multipart body for a face write. Only the JSON part name differs
     * between the create and the replace form.
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    private function faceUpload(string $partName, string $url, string $employeeNo, string $base64Jpeg): array
    {
        $metadata = json_encode([
            'faceLibType' => 'blackFD',
            'FDID' => '1',
            'FPID' => $employeeNo,
        ], JSON_UNESCAPED_SLASHES);

        $image = base64_decode($base64Jpeg, true);
        if ($image === false) {
            $image = $base64Jpeg;
        }

        $boundary = 'MIME_boundary';
        $body = "--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"{$partName}\"\r\n"
            ."Content-Type: application/json\r\n\r\n"
            .$metadata."\r\n"
            ."--{$boundary}\r\n"
            ."Content-Disposition: form-data; name=\"img\"; filename=\"face.jpg\"\r\n"
            ."Content-Type: image/jpeg\r\n\r\n"
            .$image."\r\n"
            ."--{$boundary}--\r\n";

        return [
            'url' => $url,
            'data_format' => 'boundaryData',
            'data' => base64_encode($body),
        ];
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function userSearch(int $position = 0, int $maxResults = 30): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/UserInfo/Search?format=json', [
            'UserInfoSearchCond' => [
                'searchID' => (string) now()->timestamp,
                'searchResultPosition' => max(0, $position),
                'maxResults' => max(1, min(100, $maxResults)),
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function cardSearch(int $position = 0, int $maxResults = 30): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/CardInfo/Search?format=json', [
            'CardInfoSearchCond' => [
                'searchID' => (string) now()->timestamp,
                'searchResultPosition' => max(0, $position),
                'maxResults' => max(1, min(100, $maxResults)),
            ],
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function faceSearch(string $employeeNo): array
    {
        return $this->jsonCommand('POST', '/ISAPI/Intelligent/FDLib/FDSearch?format=json', [
            'searchResultPosition' => 0,
            'maxResults' => 1,
            'faceLibType' => 'blackFD',
            'FDID' => '1',
            'FPID' => $employeeNo,
        ]);
    }

    /**
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function eventQuery(string $startTime, string $endTime, int $position = 0, int $maxResults = 30): array
    {
        return $this->jsonCommand('POST', '/ISAPI/AccessControl/AcsEvent?format=json', [
            'AcsEventCond' => [
                'searchID' => (string) now()->timestamp,
                'searchResultPosition' => max(0, $position),
                'maxResults' => max(1, min(100, $maxResults)),
                'major' => 0,
                'minor' => 0,
                'startTime' => $startTime,
                'endTime' => $endTime,
                // Walk forward so pagination advances by searchResultPosition.
                'timeReverseOrder' => false,
            ],
        ]);
    }

    /**
     * Read the terminal's own identity: product model and firmware. The push
     * registration payload does not carry a model, which left every Hikvision
     * row without one and made same-model biometric propagation impossible.
     *
     * @return array{url: string, data_format: string, data: string|null}
     */
    public function deviceInfo(): array
    {
        return [
            'url' => 'GET /ISAPI/System/deviceInfo?format=json',
            'data_format' => 'jsonData',
            'data' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{url: string, data_format: string, data: string|null}
     */
    private function jsonCommand(string $method, string $url, array $payload): array
    {
        return [
            'url' => $method.' '.$url,
            'data_format' => 'jsonData',
            'data' => base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
        ];
    }
}
