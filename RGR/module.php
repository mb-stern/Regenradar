<?php

class Regenradar extends IPSModuleStrict
{
    private const OPEN_FREE_MAP = ['liberty' => 'Liberty', 'bright' => 'Bright', 'positron' => 'Positron'];
    private const RAINBOW_LAYER = 'precip-global';

    public function Create(): void
    {
        parent::Create();

        $this->SetVisualizationType(
            defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN
                : 1
        );

        $this->RegisterPropertyInteger('OpenWeatherInstanceID', 0);
        $this->RegisterPropertyInteger('TemperatureID', 0);
        $this->RegisterPropertyInteger('HumidityID', 0);
        $this->RegisterPropertyInteger('WindSpeedID', 0);
        $this->RegisterPropertyInteger('Rain1hID', 0);

        $this->RegisterPropertyString('RadarProvider', 'rainviewer');
        $this->RegisterPropertyString('RainbowApiKey', '');
        $this->RegisterPropertyBoolean('EnableRainbowNowcast', false);
        $this->RegisterAttributeString('RainbowUsage', '{}');
        $this->RegisterTimer('RainbowNowcast', 0, 'RGR_UpdateNowcast($_IPS["TARGET"]);');
        $this->RegisterPropertyInteger('RainbowForecastHours', 1);
        $this->RegisterPropertyBoolean('EnableAutoplay', false);
        $this->RegisterPropertyBoolean('ShowTileDebug', false);
        $this->RegisterPropertyInteger('Zoom', 7);
        $this->RegisterPropertyString('MapStyle', 'street');

        // Gemerkte Variablen, auf deren VM_UPDATE die Wetter-/Forecast-Anzeige sofort aktualisiert wird.
        $this->RegisterAttributeString('WeatherWatchIDs', '[]');
        // Signatur des zuletzt an die Visualisierung übertragenen neuesten Radarframes.
        $this->RegisterAttributeString('LastRadarFrameSignature', '');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetVisualizationType(
            defined('INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN')
                ? INSTANCE_VISUALIZATION_TYPE_HTML_FULLSCREEN
                : 1
        );

        // Auch die bis zu 256 alten PNG.xx-Puffer beim Modulupdate leeren.
        foreach ($this->GetBufferList() as $name) {
            if (str_starts_with($name, 'PNG.')) $this->SetBuffer($name, '');
        }
        $this->SetBuffer('RadarMetadata', '');
        $this->SetBuffer('RainbowPause', '');
        $this->SetBuffer('RainbowErrorSnapshot', '');
        $this->SetBuffer('RainbowErrorBilder', '');
        if (!$this->ReadPropertyBoolean('EnableRainbowNowcast')) $this->SetBuffer('RainbowErrorStandort', '');
        // Bisher enthielt die Signatur unter Umständen die vollständige Tile-URL.
        $this->WriteAttributeString('LastRadarFrameSignature', '');
        // Wetter- und Forecast-Variablen überwachen: bei VM_UPDATE sofort nur die Wetterdaten neu senden.
        $this->RefreshWeatherWatchRegistrations();
        $this->ConfigureNowcast();
        $this->UpdateFormField('RainbowUsageInfo', 'caption', $this->RainbowUsageLabel());

        // Bei jeder Konfigurationsänderung das komplette HTML neu laden,
        // damit Kartenstil, Provider, Zoom, API-Key usw. sofort übernommen werden.
        $this->ReloadHtml();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data): void
    {
        if ($Message !== VM_UPDATE) {
            return;
        }

        $watchIDs = json_decode($this->ReadAttributeString('WeatherWatchIDs'), true);
        if (!is_array($watchIDs) || !in_array((int) $SenderID, array_map('intval', $watchIDs), true)) {
            return;
        }

        $this->SendDebug(
            'MessageSink',
            'VM_UPDATE von "' . IPS_GetName($SenderID) . '" (ID ' . $SenderID . ') erkannt, Wetterdaten werden aktualisiert.',
            0
        );

        // Variable wurde geändert: nur Wetter + Forecast aktualisieren, kein HTML-Reload.
        $this->UpdateWeather();
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'RainbowTile':
                $this->QueueRadarRequest((string) $Value);
                return;

            case 'RefreshRadar':
                $this->QueueRadarRequest(null);
                return;

            case 'ReloadHtml':
                $this->ReloadHtml();
                return;

            case 'SetRadarProvider':
                $provider = strtolower(trim((string) $Value));
                if (!in_array($provider, ['rainviewer', 'rainbow', 'meteoswiss'], true)) {
                    throw new Exception('Ungültiger Radar-Provider: ' . $provider);
                }

                if ($provider === $this->ReadPropertyString('RadarProvider')) {
                    return;
                }

                $this->SendDebug('SetRadarProvider', 'Radar-Provider wird auf ' . $provider . ' umgeschaltet.', 0);
                IPS_SetProperty($this->InstanceID, 'RadarProvider', $provider);
                IPS_ApplyChanges($this->InstanceID);
                return;
        }

        throw new Exception('Invalid Ident: ' . $Ident);
    }

    public function GetConfigurationForm(): string
    {
        $form = [
            'elements' => [
                [
                    'type' => 'ExpansionPanel',
                    'caption' => 'Wetterdaten',
                    'items' => [
                        [
                            'type'    => 'Label',
                            'caption' => "Das Modul erfordert eine installierte OpenWeatherOneCall Instanz. Bitte installieren Sie das Modul und legen Sie eine Instanz an."
                        ],
                        [
                            'type' => 'SelectObject',
                            'name' => 'OpenWeatherInstanceID',
                            'caption' => 'OpenWeatherOneCall Instanz',
                            'objectType' => 1
                        ],
                        [
                            'type' => 'SelectObject',
                            'name' => 'TemperatureID',
                            'caption' => 'Temperatur Variable (leer = kommt von OpenWeather)',
                            'objectType' => 2
                        ],
                        [
                            'type' => 'SelectObject',
                            'name' => 'HumidityID',
                            'caption' => 'Luftfeuchte Variable (leer = kommt von OpenWeather)',
                            'objectType' => 2
                        ],
                        [
                            'type' => 'SelectObject',
                            'name' => 'WindSpeedID',
                            'caption' => 'Wind Variable (leer = kommt von OpenWeather)',
                            'objectType' => 2
                        ],
                        [
                            'type' => 'SelectObject',
                            'name' => 'Rain1hID',
                            'caption' => 'Regen 1h Variable (leer = kommt von OpenWeather)',
                            'objectType' => 2
                        ],
                    ],
                ],
                [
                    'type' => 'ExpansionPanel',
                    'caption' => 'Radar',
                    'items' => [
                        [
                            'type' => 'Select',
                            'name' => 'RadarProvider',
                            'caption' => 'Radar Provider',
                            'options' => [
                                ['caption' => 'Rainviewer', 'value' => 'rainviewer'],
                                ['caption' => 'Rainbow', 'value' => 'rainbow'],
                                ['caption' => 'MeteoSwiss', 'value' => 'meteoswiss'],
                            ],
                        ],
                        ['type' => 'ValidationTextBox', 'name' => 'RainbowApiKey', 'caption' => 'Rainbow API-Key'],
                        [
                            'type' => 'Select',
                            'name' => 'RainbowForecastHours',
                            'caption' => 'Rainbow Zukunftsvorschau',
                            'options' => [
                                ['caption' => '1 Stunde', 'value' => 1],
                                ['caption' => '2 Stunden', 'value' => 2],
                                ['caption' => '3 Stunden', 'value' => 3],
                                ['caption' => '4 Stunden', 'value' => 4],
                            ],
                        ],
                        ['type' => 'CheckBox', 'name' => 'EnableRainbowNowcast', 'caption' => 'Rainbow-Standortprognose und Variablen aktivieren (auch bei geschlossener Kachel)'],
                        ['type' => 'Label', 'name' => 'RainbowUsageInfo', 'caption' => $this->RainbowUsageLabel()],
                        ['type' => 'CheckBox', 'name' => 'EnableAutoplay', 'caption' => 'Autoplay aktivieren'],
                        ['type' => 'CheckBox', 'name' => 'ShowTileDebug', 'caption' => 'Tile-Debug im HTML anzeigen'],
                    ],
                ],
                [
                    'type' => 'ExpansionPanel',
                    'caption' => 'Darstellung',
                    'items' => [
                        ['type' => 'Label', 'caption' => 'Zoom bis 18 vergrößert die Karte. Radarauflösung: RainViewer bis Zoom 7, Rainbow bis Zoom 12, MeteoSwiss 1 km.'],
                        ['type' => 'NumberSpinner', 'name' => 'Zoom', 'caption' => 'Start-Zoom', 'minimum' => 1, 'maximum' => 18],
                        [
                            'type' => 'Select',
                            'name' => 'MapStyle',
                            'caption' => 'Kartenstil',
                            'value' => $this->SelectedMapStyle(),
                            'options' => [
                                ['caption' => 'Street', 'value' => 'street'],
                                ['caption' => 'Topo', 'value' => 'topo'],
                                ['caption' => 'NatGeo', 'value' => 'natgeo'],
                                ['caption' => 'Satellite', 'value' => 'satellite'],
                                ['caption' => 'HOT', 'value' => 'hot'],
                                ['caption' => 'OSM FR', 'value' => 'osmfr'],
                                ['caption' => 'OpenTopo', 'value' => 'opentopo'],
                                ...array_map(static fn(string $id): array => [
                                    'caption' => 'OpenFreeMap – ' . self::OPEN_FREE_MAP[$id],
                                    'value' => 'ofm-' . $id
                                ], array_keys(self::OPEN_FREE_MAP)),
                            ],
                        ],
                    ],
                ],
            ],
            'actions' => [
                [
                    'type'  => 'RowLayout',
                    'items' => [
                        [
                                'type'   => 'Image',
                                'onClick'=> "echo 'https://paypal.me/mbstern';",
                                'image'=> "data:image/jpeg;base64,/9j/4QAYRXhpZgAASUkqAAgAAAAAAAAAAAAAAP/sABFEdWNreQABAAQAAAA8AAD/7gAOQWRvYmUAZMAAAAAB/9sAhAAGBAQEBQQGBQUGCQYFBgkLCAYGCAsMCgoLCgoMEAwMDAwMDBAMDg8QDw4MExMUFBMTHBsbGxwfHx8fHx8fHx8fAQcHBw0MDRgQEBgaFREVGh8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx8fHx//wAARCABLAGQDAREAAhEBAxEB/8QAqwABAAICAwEBAAAAAAAAAAAAAAUGAgcDBAgJAQEBAAIDAQAAAAAAAAAAAAAAAAMEAgUGARAAAQMCAwMEDwMICwAAAAAAAgEDBAAFERIGIRMHMdEUFkFRcSKyk6PDJFSEFTZGZmEyCIGxQlKSIzODkaFigmOz00QlVRgRAAICAQIDBQYFBQAAAAAAAAABAgMREgQhMQVBUWEiE/BxgaGxBpHRQhQVwfEyUiP/2gAMAwEAAhEDEQA/AN+WWywr/CS63VDfkPmeUc5CICJKKCKCqbNlAd/qNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89AOo2mvVi8YfPQDqNpr1YvGHz0A6jaa9WLxh89ARnuVr3/wC4t+97o3PSui51+9jly5vvZezhQEnob4ajd1zw1oCeoBQCgFAeZtWfik1ZbtT3W3W22284MKU7GYceR4nCFk1DMSi4KbVHHYldDT0eEoJtvLRrrN7JSaSIr/1nr3/q7Z+y/wD6tS/wtXfL5GH76Xci4aC/FPFul1j2zVFtC3dKMWmrhGMiZEyXAd6B98Iqv6WZcOzVTc9HcYuUHnHYTVb1N4Zv6tIXhQCgFAV/569g85QGWhvhqN3XPDWgJ6gFAKA4LhLbhwJMxxcG4zRvGq9psVJfzVlGOWkeN4WT53SZJyZD0lxcTfMnTVe2aqS/nru0sLBz74s6XSj7SVD6rJfTR+g+6ZIAjiRKgiiY44rsSitZ44JcT6E6Nv8ADvunok2Kpd6KNPgf3wdbREISw/prkd3t5U2OMjZbHeQ3FanHkTdVi2KAUBX/AJ69g85QGWhvhqN3XPDWgJ6gFAKAp/F+6LbOGOpZaLlLoLrIL/afTcp/W5VrYw1XRXiRXvEGeElElHKAqRLsERTFVVewiJXZS5GjTXNmAWi7GSCEJ9SXYibo+aq2h9xk9zUuco/ii26T0VKalt3C6AjaMrmYjLgpKachHhyYdqrNVLzlmj6l1aMouuvjnm/yPWPBCG8zpJ19xFQZUozax7IiIhin94VrnOuTTuS7om5+2q3Hbtv9UvyRsKtMdEKAUBX/AJ69g85QGWhvhqN3XPDWgJ6gFAKA1F+KK59E4XnGQsCuE2Oxh2xFVeX/ACq2nSIZuz3JlTeSxA8waGY3l9RzDYy0Z4/auAp4VdZHmct1aeKH4tI2xpzTl11Fcfd9uESfQCdJXCyigjgiqq7eyqVjudzCmOqXI5/Z7Ke4nohz5l8snAu6HIA7zMaZjIuJtRlI3CTtZiQRHu7a1F/XYJeRNvxOg232xNyzbJKPhzNwwYMWBDZhxG0ajRwRtpseRBHYlc3ZNzk5Pi2djVXGuKjFYijnrAzFAKAr/wA9ewecoDLQ3w1G7rnhrQE9QCgFAUzidwvtnEC3QoNwmyITcJ5XwWPkXMRAod8hiXIi7Kt7TduhtpJ5IbqVNYZp7UfBCFodyO7ZnZ10dnIYPKbYkLYtqKphuhTaSr2e1XRdO6h6revTHByv3BtmowjBOXF9hduB1knx7hc50qM6wKNAw0roEGZSJSLDMicmVKq9cvjKMYpp8cnv2ztpxnOUk1wxx9vA29XOHXigFAKAUBX/AJ69g85QGWhvhqN3XPDWgNAyeKvFSdB1ZqS36lhQbTY5xsQ7e+wwrj4K4qADSqKqSoOXl5a6JbOhOEHFuUlz4mud02m0+CNl2HjvpKPpawytX3Fm3Xy5xQffiNg4eVCVUF0hBD3YuCmdM3YWtfZ06bnJVrMUyxHcR0rVzJ5njHw3eisTG7yBRJMz3czI3TyNlJyiWTMoYJ3pouK7KgexuTxp44z8CRXw7yQvOvdM2y7rYXZo+/SiuS24IiZkjbYEeYyEVEEwBfvKlY1bWc0pY8ucGN16hFvtSbNadfNfsabjaiO7xXAefVkbcTTe8JBVcSwFEXL3tdB+w27tdWh8Fzyzj/5TdxpVznHjLGnCybGd4kaSiOtxbhPCPOyCUhlEM0aNRRVAiEVRFTkwrSrpt0lmMcx+p0b6xt4NRnLEscefDwIy6a2emah0tGsEpCgXQ3XJJ7vabTRYKnfpmH7h7anq2SjXY7F5o4x737IrX9Sc7qY0vyTznh2L3+5lh1pqVrTGlLpf3W98NuYJ4WVLLnNNgBmwXDMSonJWv29XqTUe83Vk9MWzWjf4jrYPDTrZJgC3dHJbkGNZhexzutoJqSuKCKgI2aES5fs7NbB9Kl62hPy4zkr/ALtaNXaWuBxb04xpOy3vVD7Vll3ljpLFuQjkO5FxUVEQDeEmXBVXLhVaWym5yjDzKPaSq9KKcuGS02DUNk1Da2rrZZjc63vYo2+3jhiK4EioqIqKi8qKlVrKpQlpksMkjJSWUdD569g85UZkcGmSlDolSiBvZQtSFjtoqIpOIpZBxXBExKsoYys8jx8jWHCf8PVhTTrczXdl3uoCkOuE068RCLeKICELR7tccFL8tbje9TlrxVLy4KdO1WPMuJxM6R4h6Y1/q2XbNJRb/Evyf8ZOdeZaajMoK5WVA9uVBwBQRExypguFeu+qyqCc3Fx5rvGicZPCzkgLzojqx+G9+FqdBtt8W5dOhMKQkayVcRsGx3akmJMivIuxO5U1e49Td5hxjpx8P7kcq9NWHweS5aI4d6kj6KvmpLuBzteapj/vd4oi40w5gIspjlQVyd8SdwexUM93X68IrhVBkW5oslt54WbJL6lt0hwv0/CtsCVcbeJXoAE3ycMjQXeX7mZW1y9yot51SyUpKMvJ/T6kHT+iUwhGU4/9O33/AEKzE01re3WO+WIbA1MdnOOGt2J1vExPBO9QlzKX6Q4qmC1fnuaJ2Qs1uOn9OGauGz3VdVlXpqTlnzZXt7iW01o++QdR2WTIiKMS0Wnd5s4LjKczEYIiLjji6u3kqtut5XKqaT805/L2Rc2XT7YX1uS8sK/D/J5z9SF11B4q604XJa5tjbg3i43NtqVEYdBRagNkh70yJxUVVIU2Cv5Kh28qKrtSlmKj8zdWKc4YxxyQnEfgA63EusvS7DlxuF7ksNNxl3bbUCNsKQYKRJmU1aBFXlw2VNtepZaU+CivxfYYW7b/AF7Tk1fw51fbeIQXq2QblcbMlsj26CdlnNQpUbo4CCtkryLi2WVS2duvKN1XKrS3FS1NvUspns6ZKWVnGOw2bwp0m3pjR0eAkJ23OvOuypEJ+QMtxs3S5CeAQElyiOOCcta7eXepZnOfhgsUw0xwd/569g85VUlMtDfDUb7Ccx/bWgJ6gFAdO42a0XJWVuMJiYsY95H6Q0Du7P8AWDOi5V+1KzjZKPJ4PHFPmdysD0UAoBQCgFAKAUBX8U69YY7egcn8ygIeLj0iZuen/wAc83unDo2P879L9bLsoDs+k/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAek/UHkKAiv3fvf/db/P8A4nvT+H4nd0B//9k="
                        ],
                        [
                            'type'    => 'Label',
                            'caption' => "Sag danke und unterstütze den Modulentwickler: paypal.me/mbstern"
                        ],
                    ],
                ],
            ],
        ];

        return json_encode($form, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function GetVisualizationTile(): string
    {
        $initial = [
            'type' => 'init',
            'data' => [
                'config'  => $this->BuildClientConfig(),
                'weather' => $this->BuildWeatherPayload(),
                'radar'   => $this->InitialRadarPayload()
            ]
        ];

        $initialJson = json_encode(
            $initial,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
        );

        return <<<HTML
<div id="wetterradar-root" class="wr-root">
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">

    <style>
        .wr-root {
            position: relative;
            width: 100%;
            height: 100%;
            overflow: hidden;
            font-family: system-ui, Segoe UI, Roboto, sans-serif;
            --wr-bg: rgba(40,40,40,0.85);
            --wr-text: #fff;
            --wr-panel: #2b2b2b;
            --wr-border: #444;
            --wr-btn-bg: #333;
            --wr-btn-fg: #fff;
            --wr-btn-border: #999;
            --k: 1;
            --wr-fs: calc(12px * var(--k));
            --wr-fs-small: calc(11px * var(--k));
            --wr-fs-tiny: calc(10px * var(--k));
            --wr-pad: calc(8px * var(--k));
            --wr-gap: calc(8px * var(--k));
            --wr-radius: calc(10px * var(--k));
            --wr-shadow: 0 calc(4px * var(--k)) calc(14px * var(--k)) rgba(0,0,0,.25);
            --wr-icon: calc(20px * var(--k));
            --wr-forecast-icon: calc(40px * var(--k));
            --wr-legend-swatch-w: calc(18px * var(--k));
            --wr-legend-swatch-h: calc(12px * var(--k));
            --wr-controls-w: calc(220px * var(--k));
            --wr-range-h: calc(22px * var(--k));
            --wr-btn-pad-v: calc(8px * var(--k));
            /* Script-kompatible Aliase für Tooltip-CSS */
            --bg: var(--wr-bg);
            --text: var(--wr-text);
            --pad: var(--wr-pad);
            --radius: var(--wr-radius);
            --fs-small: var(--wr-fs-small);
        }
        .wr-root.wr-light {
            --wr-bg: rgba(255,255,255,0.90);
            --wr-text: #222;
            --wr-panel: #fff;
            --wr-border: #ccc;
            --wr-btn-bg: #fff;
            --wr-btn-fg: #000;
            --wr-btn-border: #ddd;
        }
        .wr-root #map {
            width: 100%;
            height: 100%;
            z-index: 0;
        }
        .wr-panel {
            position: absolute;
            z-index: 1000;
            background: var(--wr-bg);
            color: var(--wr-text);
            border-radius: var(--wr-radius);
            padding: var(--wr-pad);
            box-shadow: var(--wr-shadow);
            backdrop-filter: blur(4px);
            font-size: var(--wr-fs);
        }
        #wr-current {
            top: 10px;
            left: 50%;
            transform: translateX(-50%);
            display: flex;
            gap: calc(var(--wr-gap) + 6px);
            align-items: center;
        }
        #wr-current .wr-value {
            display: flex;
            align-items: center;
            gap: calc(6px * var(--k));
            font-size: var(--wr-fs);
            white-space: nowrap;
        }
        #wr-current img {
            width: var(--wr-icon);
            height: var(--wr-icon);
        }
        #wr-legend {
            bottom: 10px;
            left: 10px;
            font-size: var(--wr-fs-tiny);
        }
        #wr-legend .wr-legend-entry {
            display: flex;
            align-items: center;
            gap: calc(var(--wr-gap) - 4px);
            margin-bottom: calc(4px * var(--k));
        }
        #wr-legend .wr-legend-color {
            width: var(--wr-legend-swatch-w);
            height: var(--wr-legend-swatch-h);
            border: 1px solid var(--wr-border);
        }
        #wr-legend .wr-legend-provider,
        #wr-legend .wr-legend-title {
            font-weight: 600;
            margin-bottom: calc(4px * var(--k));
            font-size: var(--wr-fs-tiny);
            white-space: nowrap;
        }
        #wr-legend .wr-provider-select {
            display: block;
            width: auto;
            max-width: 100%;
            margin: 0 0 calc(4px * var(--k));
            padding: 0 calc(16px * var(--k)) 0 0;
            border: 0;
            border-radius: 0;
            background-color: transparent;
            color: var(--wr-text);
            font: inherit;
            font-weight: 600;
            line-height: 1.2;
            cursor: pointer;
            appearance: auto;
            -webkit-appearance: menulist;
        }
        #wr-legend .wr-provider-select:focus-visible {
            outline: 1px solid var(--wr-btn-border);
            outline-offset: 2px;
        }
        #wr-legend .wr-provider-select:disabled {
            cursor: progress;
            opacity: .65;
        }
        #wr-legend .wr-provider-select option {
            color: #111;
            background: #fff;
        }
        #wr-legend .wr-legend-image {
            display: block;
            width: calc(120px * var(--k));
            max-width: 100%;
            height: calc(10px * var(--k));
            object-fit: fill;
            border: 1px solid var(--wr-border);
            background: rgba(255,255,255,.08);
            margin-bottom: calc(3px * var(--k));
        }
        #wr-legend .wr-legend-scale {
            display: flex;
            justify-content: space-between;
            gap: calc(6px * var(--k));
            font-size: calc(8px * var(--k));
            opacity: .9;
            line-height: 1.1;
        }
        #wr-legend .wr-legend-note {
            margin-top: calc(3px * var(--k));
            font-size: calc(8px * var(--k));
            opacity: .75;
            line-height: 1.1;
            max-width: calc(130px * var(--k));
        }
        #wr-forecast {
            bottom: 10px;
            right: 10px;
            display: flex;
            gap: var(--wr-gap);
            padding: calc(var(--wr-pad) - 2px) var(--wr-pad);
            border-radius: var(--wr-radius);
        }
        #wr-controls {
            top: 10px;
            right: 10px;
            width: var(--wr-controls-w);
        }
        #wr-controls .wr-row {
            display: flex;
            gap: calc(var(--wr-gap) - 2px);
            justify-content: space-between;
            margin-bottom: calc(var(--wr-gap) - 2px);
        }
        #wr-controls button {
            flex: 1;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: var(--wr-btn-pad-v) 0;
            font-size: var(--wr-fs);
            line-height: 1;
            gap: 6px;
            min-width: 0;
            border-radius: calc(var(--wr-radius) - 2px);
            background: var(--wr-btn-bg);
            color: var(--wr-btn-fg);
            border: 1px solid var(--wr-btn-border);
            -webkit-appearance: none;
            appearance: none;
            background-image: none;
            box-shadow: none;
            cursor: pointer;
        }
        #wr-controls button:hover { filter: brightness(1.08); }
        #wr-controls label {
            display: block;
            font-size: var(--wr-fs-small);
            margin: 6px 0 2px;
        }
        #wr-frame-slider {
            width: 100%;
            height: var(--wr-range-h);
        }
        #wr-frame-time {
            display: block;
            margin-top: 6px;
            font-weight: 600;
            text-align: center;
            font-size: var(--wr-fs-small);
            cursor: pointer;
        }
        .wr-ico {
            width: 14px;
            height: 14px;
            display: inline-block;
        }
        .wr-ico svg {
            width: 100%;
            height: 100%;
            display: block;
            fill: currentColor;
        }
        .wr-forecast-entry {
            text-align: center;
            cursor: default;
        }
        .wr-forecast-entry img {
            width: var(--wr-forecast-icon);
            height: var(--wr-forecast-icon);
        }
        .wr-forecast-entry .wr-day {
            font-weight: 600;
            margin-bottom: 2px;
            font-size: var(--wr-fs);
        }
        .wr-forecast-entry .wr-temp {
            font-size: var(--wr-fs-small);
            opacity: .9;
        }
        #wr-status {
            display: none;
        }
        #wr-tile-debug {
            top: 10px;
            left: 58px;
            width: max-content;
            min-width: 0;
            max-width: min(240px, calc(100% - 68px));
            box-sizing: border-box;
            display: none;
            font-size: var(--wr-fs-small);
            line-height: 1.25;
            white-space: nowrap;
        }
        #wr-tile-debug .wr-debug-title {
            font-weight: 700;
            margin-bottom: 4px;
        }
        #wr-tile-debug .wr-debug-line {
            opacity: .95;
        }
        /* Tooltip 1:1 wie im Script: gleiche Variablen, gleiche Abstände, gleicher Schatten. */
        .tooltip {
            position: fixed;
            background: var(--bg);
            color: var(--text);
            font-size: var(--fs-small);
            padding: calc(var(--pad) - 2px) var(--pad);
            border-radius: var(--radius);
            box-shadow: 0 calc(8px * var(--k)) calc(18px * var(--k)) rgba(0,0,0,.28);
            white-space: normal;
            line-height: 1.25;
            max-width: calc(220px * var(--k));
            z-index: 2000;
        }
        @media (min-width: 701px) and (max-width: 1300px) {
            #wr-current {
                display: inline-flex;
                width: max-content;
                min-width: 340px;
                max-width: 560px;
            }
            #wr-current-values { flex: 0 0 auto; }
        }

        @media (min-width: 540px) {
            #wr-controls {
                width: 130px;
            }
            #wr-controls .wr-row {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                column-gap: 2px;
                margin-bottom: 6px;
            }
            #wr-controls button {
                border-radius: 2px;
                padding: 4px 0;
                font-size: 12px;
            }
            #wr-controls label {
                font-size: 12px;
                margin: 4px 0 2px;
            }
            #wr-frame-slider {
                height: 18px;
            }
            #wr-frame-time {
                font-size: 12px;
                margin-top: 4px;
            }
            .wr-ico {
                width: 12px;
                height: 12px;
            }
        }

        @media (max-width: 700px) and (min-width: 540px) {
            #wr-current {
                top: 8px;
                left: 56px;
                right: auto;
                transform: none;
                display: inline-flex;
                width: max-content;
                min-width: 0;
                max-width: calc(100vw - 56px - 16px - (130px + 16px));
                justify-content: flex-end;
                text-align: right;
                flex-wrap: wrap;
                gap: 6px;
            }
        }

        @media (max-width: 700px) {
            #wr-tile-debug {
                left: 8px;
                right: auto;
                top: 8px;
                width: max-content;
                min-width: 0;
                max-width: calc(100% - 16px);
                font-size: 10px;
                white-space: nowrap;
            }
        }

        @media (max-width: 539px) {
            #wr-current {
                top: 8px;
                left: auto;
                right: 8px;
                transform: none;
                display: inline-flex;
                width: max-content;
                min-width: 0;
                max-width: calc(100vw - 56px - 16px);
                justify-content: flex-end;
                text-align: right;
                flex-wrap: wrap;
                gap: 6px;
            }
            #wr-controls {
                left: auto;
                right: 8px;
                width: 120px;
            }
            #wr-controls .wr-row {
                gap: 4px;
                margin-bottom: 6px;
                display: flex;
            }
            #wr-controls button {
                padding: 6px 0;
                font-size: 11px;
                border-radius: 6px;
            }
            #wr-controls label {
                font-size: 10px;
                margin: 4px 0 2px;
            }
            #wr-frame-slider {
                height: 16px;
            }
            #wr-frame-time {
                font-size: 10px;
                margin-top: 4px;
            }
        }

        /* Nur ganz am Schluss / sehr kleine Handybreite: Vorhersage rechts moderat kompakter. */
        @media (max-width: 430px) {
            #wr-forecast {
                max-width: min(200px, calc(100% - 120px));
                padding: 4px 5px;
                gap: 3px;
            }

            .wr-forecast-entry {
                flex-basis: 26px;
                min-width: 26px;
            }

            .wr-forecast-entry img {
                width: 22px;
                height: 22px;
            }

            .wr-forecast-entry .wr-day {
                font-size: 8px;
            }

            .wr-forecast-entry .wr-temp {
                font-size: 8px;
            }
        }

    </style>

    <div id="map"></div>

    <div id="wr-tile-debug" class="wr-panel"></div>

    <div id="wr-current" class="wr-panel">
        <div class="wr-value"><img src="https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/thermometer.svg" alt=""><span id="wr-temp">–</span></div>
        <div class="wr-value"><img src="https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/humidity.svg" alt=""><span id="wr-humidity">–</span></div>
        <div class="wr-value"><img src="https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/wind.svg" alt=""><span id="wr-wind">–</span></div>
        <div class="wr-value"><img src="https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/rain.svg" alt=""><span id="wr-rain">–</span></div>
        <div class="wr-value"><img src="https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/cloudy.svg" alt=""><span id="wr-clouds">–</span></div>
    </div>

    <div id="wr-controls" class="wr-panel">
        <div class="wr-row">
            <button id="wr-btn-prev" title="Vorheriger Frame" aria-label="Vorheriger">
                <span class="wr-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15.5 5.5 8.5 12l7 6.5-1.5 1.5L5.5 12l8.5-8.5 1.5 2z"/></svg></span>
            </button>
            <button id="wr-btn-play" title="Abspielen" aria-label="Abspielen">
                <span class="wr-ico" aria-hidden="true"></span>
            </button>
            <button id="wr-btn-next" title="Nächster Frame" aria-label="Nächster">
                <span class="wr-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="m8.5 5.5 1.5-2L18.5 12l-8.5 8.5-1.5-1.5 7-6.5-7-6.5z"/></svg></span>
            </button>
        </div>
        <label for="wr-frame-slider">Zeit</label>
        <input id="wr-frame-slider" type="range" min="0" max="0" step="1" value="0">
        <span id="wr-frame-time">⏳</span>
    </div>

    <div id="wr-legend" class="wr-panel"></div>

    <div id="wr-forecast" class="wr-panel"></div>
    <div id="wr-status" class="wr-panel">Initialisierung...</div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

<script>
(function wrScaleByTile(){
    function computeK(){
        const w = document.documentElement.clientWidth || window.innerWidth || 800;
        const k = Math.max(0.75, Math.min(1.0, w / 780));
        const root = document.getElementById('wetterradar-root');
        if (root) root.style.setProperty('--k', k.toFixed(3));
        if (window.wrMapRef && window.wrMapRef.invalidateSize) setTimeout(function() { window.wrMapRef.invalidateSize(); }, 0);
    }
    computeK();
    window.addEventListener('resize', computeK);
})();

const WR_INITIAL = {$initialJson};
const WR_ICON_URL = "https://raw.githubusercontent.com/basmilius/weather-icons/dev/production/fill/svg/";
const WR_ICON_MAP = {
    "01d":"clear-day","01n":"clear-night",
    "02d":"partly-cloudy-day","02n":"partly-cloudy-night",
    "03d":"cloudy","03n":"cloudy",
    "04d":"overcast","04n":"overcast",
    "09d":"rain","09n":"rain","10d":"rain","10n":"rain",
    "11d":"thunderstorms-day","11n":"thunderstorms-night",
    "13d":"snow","13n":"snow",
    "50d":"fog","50n":"fog"
};

let wrMap = null;
let wrBaseLayer = null;
let wrRadarLayer = null;
let wrData = WR_INITIAL;
let wrRadarPayload = null;
let wrConfig = (WR_INITIAL && WR_INITIAL.data && WR_INITIAL.data.config) ? WR_INITIAL.data.config : {};
let wrFrames = [];
let wrFrameIndex = 0;
let wrAnimationTimer = null;
let wrRadarRefreshTimer = null;
let wrRadarReady = false;
let wrSlowStartUntil = 0;
let wrRadarLayerCache = {};
let wrRadarObjectUrlCache = {};
let wrRadarLoadedAtCache = {};
let wrH5ReadyPromise = null;
let wrTileDebugStats = { frame: '-', provider: '-', source: '-', loadedAt: '-', started: 0, loaded: 0, errors: 0, complete: false };
const WR_ANIMATION_DELAY_MS = 1000;
const wrPlaySvg = '<svg viewBox="0 0 24 24"><path d="M8 5l12 7-12 7V5z"/></svg>';
const wrPauseSvg = '<svg viewBox="0 0 24 24"><path d="M8 5h3v14H8V5zm5 0h3v14h-3V5z"/></svg>';

function wrSetText(id, value) {
    const el = document.getElementById(id);
    if (el) { el.textContent = value || '–'; el.title = value || ''; }
}

function wrNumber(value, digits) {
    const n = Number(value);
    if (!Number.isFinite(n)) return 0;
    return Number(n.toFixed(digits || 0));
}

function wrRemoveTooltip() {
    const root = document.getElementById('wetterradar-root');
    const t = (root || document).querySelector('.tooltip');
    if (t) t.remove();
}

function wrShowForecastTooltip(entry, f) {
    wrRemoveTooltip();

    const t = document.createElement('div');
    t.className = 'tooltip';
    t.innerHTML =
        "<b style='display:block; margin-bottom:4px;'>" + wrEscapeHtml(f.description || 'Vorhersage') + "</b>" +
        "<div>💧 " + wrNumber(f.humidity, 0) + " %</div>" +
        "<div>🌡️ " + Math.round(Number(f.max || 0)) + "° / " + Math.round(Number(f.min || 0)) + "°</div>" +
        "<div>💨 " + Math.round(Number(f.wind || 0)) + " km/h</div>" +
        (Number(f.rain || 0) > 0 ? "<div>🌧️ " + Number(f.rain).toFixed(1) + " mm</div>" : "") +
        (Number(f.snow || 0) > 0 ? "<div>❄️ " + Number(f.snow).toFixed(1) + " mm</div>" : "") +
        "<div>☁️ " + Math.round(Number(f.clouds || 0)) + " %</div>";

    // Im Modul in den Root hängen, damit die Script-Variablen (--bg/--text) wirklich greifen.
    const root = document.getElementById('wetterradar-root');
    (root || document.body).appendChild(t);

    const rect = entry.getBoundingClientRect();
    const margin = 8;
    const tRect = t.getBoundingClientRect();

    let left = rect.left + rect.width / 2 - tRect.width / 2;
    if (left < margin) left = margin;

    const maxLeft = window.innerWidth - margin - tRect.width;
    if (left > maxLeft) left = maxLeft;

    t.style.left = left + "px";
    t.style.top = (rect.top - 8) + "px";
    t.style.transform = "translate(0, -100%)";
}


let wrLastImage = null;
let wrMetadataFailed = false;
let wrMetadataError = '';

function wrFrameTime(frame) {
    if (!frame || !frame.time) return 'Keine Radarframes';
    const time = new Date(frame.time * 1000);
    const stamp = (time.toDateString() === new Date().toDateString() ? '' : time.toLocaleDateString('de-CH') + ' ') + time.toLocaleTimeString();
    const latest = wrRadarPayload.provider === 'rainbow' ? wrRadarPayload.snapshot : wrFrames[wrFrames.length - 1].time;
    const minutes = Math.floor((Date.now() / 1000 - latest) / 60);
    const swiss = wrRadarPayload.provider === 'meteoswiss';
    if (minutes >= (swiss ? 15 : 25)) {
        return (minutes >= (swiss ? 30 : 45) ? '⚠ Veraltet · ' : '⚠ ') + stamp + ' · Daten ' + minutes + ' Min. alt';
    }
    return wrMetadataFailed ? '⚠ Aktualisierung fehlgeschlagen · ' + stamp : stamp;
}

function wrKeepImage(layer, frame) {
    if (wrLastImage && wrLastImage.layer !== layer) wrLastImage.layer.setOpacity(0);
    wrLastImage = {layer, frame};
    layer.setOpacity(0.5);
}

function wrShowStatus(layer, frame) {
    const fallback = wrLastImage && !wrLastImage.layer.wrDisposed ? ' · ' + wrFrameTime(wrLastImage.frame) : '';
    let label = wrFrameTime(frame);
    if (wrMetadataError) label = wrMetadataError;
    else if (layer.wrErrorMessage) label = layer.wrErrorMessage;
    else if (layer.wrLoadError) label = (layer.wrController ? 'Radarbild nicht erreichbar' : 'Radartiles nicht erreichbar') + fallback;
    else if (layer.wrLoading && wrRadarPayload.provider === 'meteoswiss') label = 'Lädt…' + fallback;
    else if (layer.wrLoading && wrPauseUntil > Date.now()) label = 'Anfragelimit · Pause';
    else if (layer.wrLoading && wrRequests.length >= 90 && wrJobs.length) label = 'Lädt… · ' + label;
    wrSetText('wr-frame-time', label);
}

function wrSetPlayState(isPlaying) {
    const btn = document.getElementById('wr-btn-play');
    if (!btn) return;
    btn.title = isPlaying ? 'Pause' : 'Abspielen';
    btn.setAttribute('aria-label', isPlaying ? 'Pause' : 'Abspielen');
    const ico = btn.querySelector('.wr-ico');
    if (ico) ico.innerHTML = isPlaying ? wrPauseSvg : wrPlaySvg;
}

function wrStopAnimation() {
    if (wrAnimationTimer) {
        clearTimeout(wrAnimationTimer);
        wrAnimationTimer = null;
    }
    wrSetPlayState(false);
}

function wrWrapFrameIndex(index) {
    if (!wrFrames.length) return 0;
    while (index >= wrFrames.length) index -= wrFrames.length;
    while (index < 0) index += wrFrames.length;
    return index;
}


function wrSetTileDebugVisible() {
    const box = document.getElementById('wr-tile-debug');
    if (!box) return;
    box.style.display = (wrConfig && wrConfig.showTileDebug) ? 'block' : 'none';
}

function wrUpdateTileDebug() {
    const box = document.getElementById('wr-tile-debug');
    if (!box) return;

    wrSetTileDebugVisible();
    if (!wrConfig || !wrConfig.showTileDebug) return;

    box.innerHTML =
        '<div class="wr-debug-title">Tile-Debug</div>' +
        '<div class="wr-debug-line">Provider: ' + wrEscapeHtml(wrTileDebugStats.provider) + '</div>' +
        '<div class="wr-debug-line">Frame: ' + wrEscapeHtml(wrTileDebugStats.frame) + '</div>' +
        '<div class="wr-debug-line">Quelle: ' + wrEscapeHtml(wrTileDebugStats.source || '-') + '</div>' +
        '<div class="wr-debug-line">Geladen um: ' + wrEscapeHtml(wrTileDebugStats.loadedAt || '-') + '</div>' +
        '<div class="wr-debug-line">Start: ' + wrTileDebugStats.started + '</div>' +
        '<div class="wr-debug-line">Geladen: ' + wrTileDebugStats.loaded + '</div>' +
        '<div class="wr-debug-line">Fehler: ' + wrTileDebugStats.errors + '</div>' +
        '<div class="wr-debug-line">Status: ' + (wrTileDebugStats.complete ? 'vollständig' : 'lädt') + '</div>';
}

// Gemeinsame Warteschlange pro Kachel. Nur der sichtbare Layer darf neue Tiles laden.
const wrPending = new Map();
const wrImages = new Map();
const wrRequests = [];
const wrJobs = [];
const wrRetries = new Map();
let wrActive = 0;
let wrPauseUntil = 0;
let wrTransportUntil = 0;
let wrWake = null;
let wrSerial = 0;
const wrClient = Math.random().toString(36).slice(2);

function wrReceiveTile(data) {
    const resolve = wrPending.get(data.id);
    if (resolve) resolve(data);
}

function wrRequestRainbow(frame, coords, signal) {
    return new Promise((resolve, reject) => {
        const id = wrClient + '-' + (++wrSerial);
        const timer = setTimeout(cancel, 16000);
        function cleanup() {
            wrPending.delete(id);
            clearTimeout(timer);
            signal.removeEventListener('abort', cancel);
        }
        function cancel() {
            if (!wrPending.has(id)) return;
            cleanup();
            if (!signal.aborted) wrTransportUntil = Date.now() + 5000;
            reject(new Error('Rainbow-Anfrage abgebrochen'));
        }
        signal.addEventListener('abort', cancel, {once:true});
        wrPending.set(id, data => {
            cleanup();
            resolve(data);
        });
        try {
            const result = requestAction('RainbowTile', JSON.stringify({
                id, snapshot:frame.snapshot, offset:frame.offset, z:coords.z, x:coords.x, y:coords.y
            }));
            if (result === false) cancel();
            else Promise.resolve(result).then(value => { if (value === false) cancel(); }, cancel);
        } catch (e) { cancel(); }
    });
}

async function wrFetchTile(job) {
    const {controller, frame, coords, url, image, done, key} = job;
    const signal = controller.signal;
    const timer = setTimeout(() => controller.abort(), 18000);
    try {
        const response = url ? await fetch(url, {signal, cache:job.retry ? 'reload' : 'default'})
                             : await wrRequestRainbow(frame, coords, signal);
        if (response.status === 429) {
            wrPauseUntil = Date.now() + 60000;
            if (wrRadarLayer && !job.disposed) wrShowStatus(wrRadarLayer, frame);
        }
        if (response.status !== 200) {
            const error = new Error('HTTP ' + response.status);
            if (!url) error.rainbowMessage = response.message;
            throw error;
        }
        const src = url ? await response.blob() : 'data:image/png;base64,' + response.png;
        if (!job.disposed) {
            wrImages.set(key, src);
            if (wrImages.size > 512) wrImages.delete(wrImages.keys().next().value);
            wrUseImage(job, src);
        }
    } catch (error) {
        if (!job.disposed) done(error, image);
    } finally {
        clearTimeout(timer);
    }
}

function wrUseImage(job, src) {
    const {image, done, key} = job;
    image.onload = () => { if (!job.disposed) done(null, image); };
    image.onerror = () => {
        wrImages.delete(key);
        if (!job.disposed) done(new Error('PNG nicht lesbar'), image);
    };
    if (typeof src === 'string') image.src = src;
    else image.src = job.blobUrl = URL.createObjectURL(src);
}

function wrPump() {
    clearTimeout(wrWake);
    if (!wrRadarReady || !wrVisible()) return;
    const limit = Date.now() < wrSlowStartUntil ? 1 : 4;
    while (wrActive < limit && wrJobs.length) {
        const job = wrJobs[0];
        if (job.disposed) { wrJobs.shift(); continue; }
        const now = Date.now();
        while (wrRequests.length && wrRequests[0] <= now - 60000) wrRequests.shift();
        const wait = Math.max(wrPauseUntil, job.url ? 0 : wrTransportUntil, job.url && wrRequests.length >= 90 ? wrRequests[0] + 60000 : 0) - now;
        if (wait > 0) {
            if (wrRadarLayer) wrShowStatus(wrRadarLayer, job.frame);
            wrWake = setTimeout(wrPump, wait);
            return;
        }
        wrJobs.shift();
        if (job.url) wrRequests.push(now);
        wrActive++;
        wrFetchTile(job).finally(() => { wrActive--; wrPump(); });
    }
}

function wrPngLayer(frame, template, maxNativeZoom) {
    const layer = L.gridLayer({tileSize:256, opacity:0, maxNativeZoom, maxZoom:18, updateWhenIdle:true});
    layer.createTile = function(coords, done) {
        const image = new Image();
        image.alt = '';
        const url = template ? L.Util.template(template, coords) : null;
        const key = url || [frame.snapshot, frame.offset, coords.z, coords.x, coords.y].join('/');
        const job = {frame, coords, done, image, key, url, retry:wrRetries.has(layer.wrKey), controller:new AbortController()};
        image.wrJob = job;
        if (wrImages.has(key)) wrUseImage(job, wrImages.get(key));
        else {
            wrJobs.push(job);
            queueMicrotask(wrPump);
        }
        return image;
    };
    layer.on('tileunload', event => {
        const job = event.tile.wrJob;
        if (!job) return;
        job.disposed = true;
        job.controller.abort();
        job.image.onload = job.image.onerror = null;
        if (job.blobUrl) URL.revokeObjectURL(job.blobUrl);
        delete job.image.wrJob;
    });
    return layer;
}

function wrRetry(layer, frame, key) {
    if (layer.wrDisposed || layer.wrRetryTimer || wrRadarLayer !== layer) return;
    const attempt = wrRetries.get(key) || 0;
    if (attempt >= 3) return;
    const delay = Math.max([5000, 15000, 60000][attempt], wrPauseUntil - Date.now());
    layer.wrRetryTimer = setTimeout(() => {
        layer.wrRetryTimer = null;
        if (wrRadarLayer !== layer || !layer.wrLoadError || !wrRadarReady || !wrVisible()) return;
        wrRetries.set(key, attempt + 1);
        wrDisposeLayer(key, layer);
        wrShowFrame(wrFrameIndex);
    }, delay);
}

function wrDisposeLayer(key, layer) {
    layer.wrDisposed = true;
    clearTimeout(layer.wrRetryTimer);
    if (layer.wrController) layer.wrController.abort();
    wrMap.removeLayer(layer);
    if (wrRadarLayer === layer) wrRadarLayer = null;
    delete wrRadarLayerCache[key];
    if (wrRadarObjectUrlCache[key]) URL.revokeObjectURL(wrRadarObjectUrlCache[key]);
    delete wrRadarObjectUrlCache[key];
    delete wrRadarLoadedAtCache[key];
}
function wrAttachTileDebug(layer, frame, layerType, cacheKey) {
    const stats = layer.wrStats = {
        frame: new Date(frame.time * 1000).toLocaleTimeString(),
        provider: wrRadarPayload.provider,
        source: layerType === 'image' ? 'HDF5 → PNG' : 'Neu angefordert',
        loadedAt:'-', started:0, loaded:0, errors:0, complete:false
    };
    function display() {
        if (wrRadarLayer !== layer || layer.wrDisposed) return;
        wrTileDebugStats = stats;
        wrUpdateTileDebug();
    }
    function complete(failed) {
        if (layer.wrDisposed) return;
        layer.wrLoading = false;
        layer.wrLoadError = failed;
        stats.complete = true;
        if (!failed) {
            stats.loadedAt = new Date().toLocaleTimeString();
            wrRadarLoadedAtCache[cacheKey] = stats.loadedAt;
            wrRetries.delete(cacheKey);
            if (layerType === 'image' && wrRadarLayer === layer) wrKeepImage(layer, frame);
        } else {
            wrRetry(layer, frame, cacheKey);
        }
        if (wrRadarLayer === layer) wrShowStatus(layer, frame);
        display();
    }
    if (layerType === 'image') {
        stats.started = 1;
        layer.on('load', () => {
            if (!layer.wrRealImage) return;
            stats.loaded = 1;
            complete(false);
        });
        layer.on('error', () => { stats.errors++; complete(true); });
        return layer;
    }
    const failedTiles = new Map();
    const tileKey = event => event && event.coords
        ? [event.coords.z, event.coords.x, event.coords.y].join('/') : 'unknown';
    layer.on('tileloadstart', () => {
        stats.started++;
        stats.complete = false;
        layer.wrLoading = true;
        display();
    });
    function clearFailure(event) {
        if (failedTiles.delete(tileKey(event))) updateFailure();
    }
    function updateFailure() {
        layer.wrLoadError = failedTiles.size > 0;
        layer.wrErrorMessage = Array.from(failedTiles.values()).find(Boolean) || '';
        if (wrRadarLayer === layer && !layer.wrDisposed) wrShowStatus(layer, frame);
    }
    layer.on('tileload', event => { clearFailure(event); stats.loaded++; display(); });
    layer.on('tileunload', clearFailure);
    layer.on('tileerror', event => {
        failedTiles.set(tileKey(event), event.error?.rainbowMessage);
        updateFailure();
        stats.errors++;
        display();
    });
    layer.on('load', () => complete(failedTiles.size > 0));
    return layer;
}

let wrH5Queue = Promise.resolve();
let wrProjection = null;
let wrColors = null;

function wrGetH5Module() {
    if (!wrH5ReadyPromise) {
        wrH5ReadyPromise = new Promise((resolve, reject) => {
            if (window.h5wasm) return resolve(window.h5wasm.ready);
            const script = document.createElement('script');
            const timer = setTimeout(() => script.onerror(), 20000);
            script.src = 'https://cdn.jsdelivr.net/npm/h5wasm@0.10.3/dist/iife/h5wasm.min.js';
            script.onload = () => {
                clearTimeout(timer);
                if (window.h5wasm) resolve(window.h5wasm.ready);
                else reject(new Error('HDF5 fehlt'));
            };
            script.onerror = () => {
                clearTimeout(timer);
                script.remove();
                reject(new Error('HDF5 nicht verfügbar'));
            };
            document.head.appendChild(script);
        }).catch(error => { wrH5ReadyPromise = null; throw error; });
    }
    return wrH5ReadyPromise;
}

function wrProjectionIndices(bounds, width, height) {
    const key = JSON.stringify([bounds, width, height]);
    if (wrProjection && wrProjection.key === key) return wrProjection.indices;
    const [[south, west], [north, east]] = bounds;
    const indices = new Int32Array(width * height).fill(-1);
    for (let y = 0; y < height; y++) {
        const lat = wrMeteoswissLatitude(y, height, south, north);
        for (let x = 0; x < width; x++) {
            const lon = west + ((x + 0.5) / width) * (east - west);
            const [e, n] = wrLv95FromWgs84(lat, lon);
            const sx = Math.floor((e - 2255000) / 1000);
            const sy = Math.floor((1480000 - n) / 1000);
            if (sx >= 0 && sx < width && sy >= 0 && sy < height) indices[y * width + x] = sy * width + sx;
        }
    }
    wrProjection = {key, indices};
    return indices;
}

function wrQueueImage(frame, layer, key) {
    layer.wrController = new AbortController();
    layer.wrLoading = true;
    wrH5Queue = wrH5Queue.then(() => {
        if (!layer.wrDisposed) return wrBuildMeteoswissImage(frame, layer, key);
    }).catch(error => {
        if (!layer.wrDisposed) layer.fire('error', {error});
    });
}

function wrLv95FromWgs84(lat, lon) {
    const latp = (lat * 3600 - 169028.66) / 10000;
    const lonp = (lon * 3600 - 26782.5) / 10000;
    const east = 2600072.37 + 211455.93 * lonp - 10938.51 * lonp * latp
        - 0.36 * lonp * latp * latp - 44.54 * lonp * lonp * lonp;
    const north = 1200147.07 + 308807.95 * latp + 3745.25 * lonp * lonp
        + 76.63 * latp * latp - 194.56 * lonp * lonp * latp
        + 119.79 * latp * latp * latp;
    return [east, north];
}

// Gemeinsame offizielle Universal-Blue-Tabelle. dBZ -> mm/h ist nur eine Z-R-Näherung.
function wrRadarColor(dbz) {
    const palette = wrConfig && wrConfig.radarPalette;
    if (!palette || !Number.isFinite(dbz)) return [0, 0, 0, 0];
    const index = Math.max(0, Math.min(palette.colors.length - 1, Math.round(dbz) - palette.dbzMin));
    if (!wrColors) {
        wrColors = palette.colors.map(hex => [1, 3, 5, 7].map(offset => parseInt(hex.slice(offset, offset + 2), 16)));
    }
    return wrColors[index];
}

function wrMeteoswissColor(value) {
    if (!Number.isFinite(value) || value <= 0) return [0, 0, 0, 0];
    const palette = wrConfig && wrConfig.radarPalette;
    if (!palette) return [0, 0, 0, 0];
    return wrRadarColor(10 * Math.log10(palette.zrA * Math.pow(value, palette.zrB)));
}

// Leaflet imageOverlay streckt das Bild in Web Mercator, nicht linear im Breitengrad.
function wrMeteoswissLatitude(row, height, south, north) {
    const toMercator = lat => Math.log(Math.tan(Math.PI / 4 + lat * Math.PI / 360));
    const top = toMercator(north);
    const bottom = toMercator(south);
    const projected = top - ((row + 0.5) / height) * (top - bottom);
    return (2 * Math.atan(Math.exp(projected)) - Math.PI / 2) * 180 / Math.PI;
}

async function wrBuildMeteoswissImage(frame, layer, cacheKey) {
    if (!wrRadarReady || !wrVisible()) throw new Error('Radar pausiert');
    const Module = await wrGetH5Module();
    if (layer.wrDisposed) return;
    if (!wrRadarReady || !wrVisible()) throw new Error('Radar pausiert');
    const controller = layer.wrController;
    const timer = setTimeout(() => controller.abort(), 15000);
    let bytes;
    try {
        const response = await fetch(frame.url, {cache:wrRetries.has(cacheKey) ? 'reload' : 'default', signal:controller.signal});
        if (!response.ok) throw new Error('HTTP ' + response.status);
        bytes = new Uint8Array(await response.arrayBuffer());
    } finally {
        clearTimeout(timer);
    }
    if (layer.wrDisposed) return;
    const filename = '/tmp/rzc-' + frame.time + '.h5';
    const canvas = document.createElement('canvas');
    let file;
    try {
        Module.FS.writeFile(filename, bytes);
        file = new h5wasm.File(filename, 'r');
        const dataset = file.get('dataset1/data1/data');
        const [height, width] = dataset.shape;
        if (width !== 710 || height !== 640) throw new Error('Unerwartetes RZC-Raster');
        const values = dataset.value;
        const indices = wrProjectionIndices(frame.bounds, width, height);
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        const image = ctx.createImageData(width, height);
        for (let i = 0; i < indices.length; i++) {
            const value = values[indices[i]];
            if (value > 0 && Number.isFinite(value)) image.data.set(wrMeteoswissColor(value), i * 4);
        }
        ctx.putImageData(image, 0, 0);
    } finally {
        try { if (file) file.close(); }
        finally { try { Module.FS.unlink(filename); } catch (e) {} }
    }
    const blob = await new Promise(resolve => canvas.toBlob(resolve, 'image/png'));
    canvas.width = canvas.height = 0;
    if (layer.wrDisposed) return;
    if (!blob) throw new Error('PNG-Erzeugung fehlgeschlagen');
    const objectUrl = URL.createObjectURL(blob);
    wrRadarObjectUrlCache[cacheKey] = objectUrl;
    layer.wrRealImage = true;
    layer.setUrl(objectUrl);
}

function wrBuildRadarLayer(frame) {
    if (!wrRadarPayload || !frame) return null;

    const cacheKey = wrRadarCacheKey(frame);
    let layer = null;

    if (wrRadarPayload.provider === 'rainviewer') {
        const host = wrRadarPayload.host || '';
        const tileSize = window.devicePixelRatio >= 2 ? 512 : 256;
        layer = wrPngLayer(frame, host + frame.path + '/' + tileSize + '/{z}/{x}/{y}/2/1_1.png', 7);
    }

    if (wrRadarPayload.provider === 'rainbow') {
        layer = wrPngLayer(frame, null, 12);
    }

    if (wrRadarPayload.provider === 'meteoswiss') {
        const bounds = frame.bounds || [[43.619, 2.68942], [49.3744, 12.4623]];
        const transparentPixel = 'data:image/gif;base64,R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';
        layer = L.imageOverlay(transparentPixel, bounds, {
            opacity: 0,
            interactive: false,
            crossOrigin: false
        });
        wrAttachTileDebug(layer, frame, 'image', cacheKey);
        wrQueueImage(frame, layer, cacheKey);
        return layer;
    }

    return wrAttachTileDebug(layer, frame, 'tile', cacheKey);
}

function wrRadarCacheKey(frame) {
    if (!wrRadarPayload || !frame) return '';

    // Wichtig: nicht nach Index cachen, weil sich die Timeline beim nächsten Radar-Update verschiebt.
    // Der Key enthält Provider + Zeit + Tile-Quelle. Dadurch werden unveränderte Frames wiederverwendet,
    // aber Provider-/Layer-/Farbwechsel oder neue URLs trotzdem sauber neu geladen.
    if (wrRadarPayload.provider === 'rainviewer') {
        return 'rainviewer|' + String(frame.time || '') + '|' + String(frame.path || '');
    }

    if (wrRadarPayload.provider === 'rainbow') {
        return 'rainbow|' + String(frame.snapshot) + '|' + String(frame.offset);
    }

    if (wrRadarPayload.provider === 'meteoswiss') {
        return 'meteoswiss|' + String(frame.time || '') + '|' + String(frame.url || '');
    }

    return String(frame.time || '') + '|' + JSON.stringify(frame);
}

function wrPruneRadarLayerCache(validKeys) {
    for (const [key, layer] of Object.entries(wrRadarLayerCache)) {
        if (!validKeys[key] || layer.wrLoadError) wrDisposeLayer(key, layer);
    }
    for (const key of wrRetries.keys()) if (!validKeys[key]) wrRetries.delete(key);
    if (wrLastImage && wrLastImage.layer.wrDisposed) wrLastImage = null;
}

function wrShowFrame(index) {
    if (!wrRadarReady || !wrVisible() || !wrMap || !wrFrames.length) return;
    index = wrWrapFrameIndex(index);
    const frame = wrFrames[index];
    const key = wrRadarCacheKey(frame);
    const slider = document.getElementById('wr-frame-slider');
    const previous = wrRadarLayer;
    if (previous && previous !== wrRadarLayerCache[key]) {
        if (previous.wrController) {
            if (previous.wrLoading) wrDisposeLayer(previous.wrKey, previous);
        } else {
            // Vom Kartenereignis abmelden. Bereits geladene PNGs bleiben im Bildcache.
            wrDisposeLayer(previous.wrKey, previous);
        }
    }
    let layer = wrRadarLayerCache[key];
    if (!layer) {
        layer = wrBuildRadarLayer(frame);
        if (!layer) return;
        layer.wrKey = key;
        wrRadarLayerCache[key] = layer;
    }
    wrRadarLayer = layer;
    wrFrameIndex = index;
    if (!wrMap.hasLayer(layer)) layer.addTo(wrMap);
    if (!layer.wrController) layer.setOpacity(0.5);
    else if (!layer.wrLoading && !layer.wrLoadError) wrKeepImage(layer, frame);
    if (layer.wrLoadError) wrRetry(layer, frame, key);
    wrTileDebugStats = layer.wrStats;
    wrUpdateTileDebug();
    if (slider) slider.value = String(index);
    wrShowStatus(layer, frame);
}

function wrPlayAnimation() {
    wrStopAnimation();
    wrSetPlayState(true);

    function step() {
        if (!wrRadarLayer || !wrRadarLayer.wrLoading) wrShowFrame(wrFrameIndex + 1);
        wrAnimationTimer = setTimeout(step, WR_ANIMATION_DELAY_MS);
    }

    wrAnimationTimer = setTimeout(step, WR_ANIMATION_DELAY_MS);
}

function wrToggleAnimation() {
    if (wrAnimationTimer) {
        wrStopAnimation();
        return;
    }
    wrPlayAnimation();
}

function wrClearRadarLayers() {
    wrPruneRadarLayerCache({});
    wrImages.clear();
}

function wrSetupControls() {
    wrSetPlayState(false);

    const prev = document.getElementById('wr-btn-prev');
    const next = document.getElementById('wr-btn-next');
    const play = document.getElementById('wr-btn-play');
    const slider = document.getElementById('wr-frame-slider');

    if (prev) prev.addEventListener('click', function() { wrStopAnimation(); wrShowFrame(wrFrameIndex - 1); });
    if (next) next.addEventListener('click', function() { wrStopAnimation(); wrShowFrame(wrFrameIndex + 1); });
    if (play) play.addEventListener('click', wrToggleAnimation);
    if (slider) slider.addEventListener('input', function(e) {
        wrStopAnimation();
        wrShowFrame(parseInt(e.target.value, 10));
    });
}

function wrRenderForecast(forecast) {
    const box = document.getElementById('wr-forecast');
    if (!box) return;

    box.innerHTML = '';

    if (!Array.isArray(forecast) || forecast.length === 0) {
        box.style.display = 'none';
        return;
    }

    box.style.display = 'flex';

    forecast.forEach(function(f) {
        if (!f || !f.dt) return;

        const d = new Date(Number(f.dt) * 1000);
        const day = d.toLocaleDateString('de-CH', { weekday: 'short' });
        const mappedIcon = WR_ICON_MAP[f.icon] || 'not-available';
        const icon = WR_ICON_URL + mappedIcon + '.svg';

        const entry = document.createElement('div');
        entry.className = 'wr-forecast-entry';
        entry.innerHTML =
            "<div class='wr-day'>" + day + "</div>" +
            "<img alt='' src='" + icon + "'>" +
            "<div class='wr-temp'>" + Math.round(Number(f.max || 0)) + "°/" + Math.round(Number(f.min || 0)) + "°</div>";

        entry.addEventListener('mouseenter', function() {
            wrShowForecastTooltip(entry, f);
        });
        entry.addEventListener('mouseleave', wrRemoveTooltip);

        box.appendChild(entry);
    });
}

function wrEscapeHtml(value) {
    return String(value == null ? '' : value)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

function wrRenderLegend(legend) {
    const box = document.getElementById('wr-legend');
    if (!box) return;

    if (!legend) {
        box.style.display = 'none';
        return;
    }

    box.style.display = 'block';
    box.innerHTML = '';

    if (legend.provider) {
        const providerNames = {
            rainviewer: 'RainViewer',
            rainbow: 'Rainbow',
            meteoswiss: 'MeteoSwiss'
        };
        const currentProvider = (wrConfig && wrConfig.radarProvider)
            ? String(wrConfig.radarProvider)
            : String((wrRadarPayload && wrRadarPayload.provider) || 'rainviewer');
        const providerSelect = document.createElement('select');
        providerSelect.className = 'wr-provider-select';
        providerSelect.title = 'Radar-Provider wechseln';
        providerSelect.setAttribute('aria-label', 'Radar-Provider wechseln');

        Object.keys(providerNames).forEach(function(value) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = providerNames[value];
            option.selected = value === currentProvider;
            providerSelect.appendChild(option);
        });

        providerSelect.addEventListener('change', function() {
            const selectedProvider = providerSelect.value;
            if (selectedProvider === currentProvider) return;
            const wasPlaying = wrAnimationTimer !== null;
            providerSelect.disabled = true;
            wrStopAnimation();
            wrStopRadarRefreshTimer();
            const timeout = setTimeout(recover, 10000);
            function recover() {
                clearTimeout(timeout);
                if (!providerSelect.isConnected || !providerSelect.disabled) return;
                providerSelect.disabled = false;
                providerSelect.value = currentProvider;
                wrStartRadarRefreshTimer();
                if (wasPlaying && wrVisible()) wrPlayAnimation();
                wrSetText('wr-frame-time', 'Anbieterwechsel fehlgeschlagen');
            }
            try {
                const result = requestAction('SetRadarProvider', selectedProvider);
                if (result === false) recover();
                else Promise.resolve(result).catch(recover);
            } catch (e) { recover(); }
        });
        box.appendChild(providerSelect);
    }

    if (legend.title) {
        const title = document.createElement('div');
        title.className = 'wr-legend-title';
        title.textContent = legend.title;
        box.appendChild(title);
    }

    if (legend.type === 'image' && legend.image) {
        const img = document.createElement('img');
        img.className = 'wr-legend-image';
        img.alt = legend.title || 'Radar-Farbskala';
        img.src = legend.image;
        box.appendChild(img);

        const scale = document.createElement('div');
        scale.className = 'wr-legend-scale';
        scale.innerHTML = '<span>leicht</span><span>stark</span>';
        box.appendChild(scale);

        if (legend.note) {
            const note = document.createElement('div');
            note.className = 'wr-legend-note';
            note.textContent = legend.note;
            box.appendChild(note);
        }
        return;
    }

    if (Array.isArray(legend.entries)) {
        legend.entries.forEach(function(entry) {
            const row = document.createElement('div');
            row.className = 'wr-legend-entry';
            row.innerHTML =
                '<div class="wr-legend-color" style="background:' + wrEscapeHtml(entry.color || '#999') + ';"></div> ' +
                wrEscapeHtml(entry.label || '');
            box.appendChild(row);
        });
    }
}

function wrRenderWeather(payload) {
    if (!payload || !payload.current) return;

    wrSetText('wr-temp', payload.current.temperature);
    wrSetText('wr-humidity', payload.current.humidity);
    wrSetText('wr-wind', payload.current.wind);
    wrSetText('wr-rain', payload.current.rain);
    wrSetText('wr-clouds', payload.current.clouds);
    wrRenderForecast(payload.forecast || []);
}

function wrLoadMapAsset(url, css = false) {
    return new Promise((resolve, reject) => {
        const asset = document.createElement(css ? 'link' : 'script');
        if (css) {
            asset.rel = 'stylesheet';
            asset.href = url;
        } else {
            asset.src = url;
        }
        asset.onload = resolve;
        asset.onerror = () => reject(new Error(url));
        document.head.appendChild(asset);
    });
}

async function wrOpenFreeMap(style, useStreet) {
    const dist = 'https://unpkg.com/maplibre-gl@5.15.0/dist/maplibre-gl';
    const credits = '<a href="https://openfreemap.org/">OpenFreeMap</a> © <a href="https://openmaptiles.org/">OpenMapTiles</a> Data from <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>';
    let layer, gl, timer, failed = false;

    function fallback() {
        if (failed) return;
        failed = true;
        clearTimeout(timer);
        if (layer && wrMap.hasLayer(layer)) {
            // Bei fehlendem WebGL kann der Konstruktor vor der Initialisierung abbrechen.
            if (!gl) layer.onRemove = () => wrMap.getPane('wrBase').replaceChildren();
            wrMap.removeLayer(layer);
        }
        useStreet();
    }

    try {
        timer = setTimeout(fallback, 20000);
        await Promise.all([wrLoadMapAsset(dist + '.css', true), wrLoadMapAsset(dist + '.js')]);
        if (failed) return;
        await wrLoadMapAsset('https://unpkg.com/@maplibre/maplibre-gl-leaflet@0.1.4/leaflet-maplibre-gl.js');
        if (failed) return;

        // Unterhalb des Leaflet-TilePane bleiben alle Radar-Ebenen sichtbar.
        const pane = wrMap.createPane('wrBase');
        pane.style.zIndex = '150';
        pane.style.pointerEvents = 'none';
        layer = L.maplibreGL({
            pane: 'wrBase',
            style: 'https://tiles.openfreemap.org/styles/' + style,
            attributionControl: {customAttribution: credits}
        });
        layer.addTo(wrMap);
        gl = layer.getMaplibreMap();
        gl.on('style.load', () => clearTimeout(timer));
        gl.on('webglcontextlost', fallback);
        wrBaseLayer = layer;
    } catch (error) {
        fallback();
    }
}

function wrFollowTheme() {
    const root = document.getElementById('wetterradar-root');
    if (!root) return;

    // Der Browser löst auch Hexfarben und verschachtelte CSS-Variablen auf.
    const probe = document.createElement('span');
    probe.style.cssText = 'display:none;background-color:var(--card-color,transparent);color:var(--content-color,transparent)';
    root.appendChild(probe);

    function isLight(color) {
        if (!color.startsWith('rgb')) return null;
        const channels = color.match(/[0-9.]+/g);
        if (!channels || channels.length < 3 || Number(channels[3]) === 0) return null;
        const [r, g, b] = channels.map(Number);
        return 0.299 * r + 0.587 * g + 0.114 * b >= 128;
    }

    function update() {
        const style = getComputedStyle(probe);
        const background = isLight(style.backgroundColor);
        const text = isLight(style.color);
        if (background === null && text === null) return;
        const light = background ?? !text;
        if (root.classList.contains('wr-light') === light) return;
        root.classList.toggle('wr-light', light);
    }

    const observer = new MutationObserver(update);
    for (const element of [document.documentElement, document.body]) {
        observer.observe(element, {attributes:true});
    }
    observer.observe(document.head, {childList:true, characterData:true, subtree:true, attributes:true});
    document.addEventListener('visibilitychange', update);
    update();
}

function wrInitMap(config) {
    if (!config || wrMap) return;

    wrRenderLegend(config.legend || null);
    wrSetTileDebugVisible();

    wrMap = L.map('map', {
        zoomControl: true,
        attributionControl: true,
        maxZoom: config.radarMaxZoom || 7
    }).setView([config.lat, config.lon], config.zoom || 7);
    window.wrMapRef = wrMap;

    const options = {
        maxZoom: config.radarMaxZoom || 7,
        maxNativeZoom: 17,
        attribution: config.mapAttribution || ''
    };

    if (Array.isArray(config.mapSubdomains) && config.mapSubdomains.length > 0) {
        options.subdomains = config.mapSubdomains;
    }

    function useRaster() {
        wrBaseLayer = L.tileLayer(config.mapTileUrl, options).addTo(wrMap);
    }
    if (config.openFreeMapStyle) wrOpenFreeMap(config.openFreeMapStyle, useRaster);
    else useRaster();
    L.marker([config.lat, config.lon]).addTo(wrMap).bindPopup('Standort');
}

function wrRenderRadar(payload) {
    if (!payload || !wrMap) return;
    wrMetadataFailed = !Array.isArray(payload.frames) || !payload.frames.length;
    wrMetadataError = wrMetadataFailed && payload.provider === 'rainbow' ? payload.error || '' : '';
    if (wrMetadataFailed && wrRadarPayload && wrRadarPayload.provider === payload.provider && wrFrames.length) {
        if (wrRadarLayer) wrShowStatus(wrRadarLayer, wrFrames[wrFrameIndex]);
        return;
    }
    wrRetries.clear();

    // Bei einer laufenden Animation den Zustand über das Radar-Update hinweg erhalten.
    const wasPlaying = wrAnimationTimer !== null;
    wrStopAnimation();
    if (wrMap.attributionControl) {
        const credits = {
            rainviewer: 'Weather data by <a href="https://www.rainviewer.com/">RainViewer</a>',
            rainbow: '<a href="https://www.rainbow.ai/">Rainbow Weather</a>',
            meteoswiss: '<a href="https://www.meteoswiss.admin.ch/">MeteoSwiss Open Data</a> (CC BY)'
        };
        Object.values(credits).forEach(credit => wrMap.attributionControl.removeAttribution(credit));
        if (credits[payload.provider]) wrMap.attributionControl.addAttribution(credits[payload.provider]);
    }
    wrRadarPayload = payload;

    wrFrames = Array.isArray(payload.frames) ? payload.frames.slice() : [];

    // Bestehende Radar-TileLayer behalten, solange der Frame in der neuen Timeline noch existiert.
    // So werden unveränderte Frames beim Timer-Update nicht unnötig neu geladen.
    const validCacheKeys = {};
    wrFrames.forEach(function(frame) {
        const key = wrRadarCacheKey(frame);
        if (key) validCacheKeys[key] = true;
    });
    wrPruneRadarLayerCache(validCacheKeys);

    const slider = document.getElementById('wr-frame-slider');

    if (!wrFrames.length) {
        if (slider) {
            slider.max = '0';
            slider.value = '0';
        }
        wrSetText('wr-frame-time', payload.error || 'Keine Radardaten');
        return;
    }

    if (slider) {
        slider.max = String(wrFrames.length - 1);
        slider.value = '0';
    }

    // RainViewer und MeteoSwiss zeigen den neuesten vorhandenen Messframe.
    // Rainbow startet unabhängig von der konfigurierten Zukunftsdauer exakt beim Snapshot "jetzt".
    if (payload.provider === 'rainviewer' || payload.provider === 'meteoswiss') {
        wrFrameIndex = wrFrames.length - 1;
    } else if (payload.provider === 'rainbow' && payload.snapshot) {
        const currentIndex = wrFrames.findIndex(function(frame) {
            return Number(frame.time) === Number(payload.snapshot);
        });
        wrFrameIndex = currentIndex >= 0 ? currentIndex : 0;
    } else {
        wrFrameIndex = 0;
    }

    wrShowFrame(wrFrameIndex);

    // Konfiguriertes Autoplay startet initial automatisch. Wurde die Animation
    // manuell gestartet, läuft sie nach einem Poll ebenfalls weiter.
    if (document.visibilityState === 'visible' && (wasPlaying || (wrConfig && wrConfig.enableAutoplay))) {
        wrPlayAnimation();
    }
}

function wrHandlePayload(payload) {
    if (!payload || !payload.type) return;
    if (payload.type === 'tile') {
        wrReceiveTile(payload.data);
        return;
    }
    wrData = payload;
    if (payload.data && payload.data.config) {
        wrConfig = payload.data.config;
        wrRenderLegend(wrConfig.legend || null);
        wrSetTileDebugVisible();
    }

    if (payload.type === 'reload') {
        try {
            window.location.reload();
            return;
        } catch (e) {
            if (payload.data) {
                wrRenderWeather(payload.data.weather);
                wrLastReply = null;
                wrLatestRadar = null;
                wrRefreshRadar();
            }
            return;
        }
    }

    if (payload.type === 'init') {
        wrRenderWeather(payload.data.weather);
        // Symcon kann älteres HTML wiederverwenden. Nur frische Metadaten übernehmen.
        const radar = payload.data.radar;
        const updated = Number(radar?.updatedAt) * 1000;
        const age = Date.now() - updated;
        if (radar?.frames?.length && age >= 0 && age < WR_RADAR_REFRESH_MS) {
            wrLatestRadar = radar;
            wrLastReply = updated;
        }
        return;
    }

    if (payload.type === 'weather') {
        wrRenderWeather(payload.data);
        return;
    }

    if (payload.type === 'radar') {
        wrLatestRadar = payload.data;
        wrLastReply = Date.now();
        wrReplyDeadline = 0;
        wrUseRadarReply();
        return;
    }
}

function handleMessage(message) {
    try {
        const payload = JSON.parse(message);
        wrHandlePayload(payload);
    } catch (e) {
        wrSetText('wr-status', 'Fehler: ' + e.message);
    }
}


const WR_RADAR_REFRESH_MS = 60000;
let wrInView = !('IntersectionObserver' in window);
let wrPageHidden = false;
let wrStarted = false;
let wrRefreshRequest = null;
let wrReplyDeadline = 0;
let wrFailures = 0;
let wrLastReply = null;
let wrLatestRadar = null;

function wrVisible() {
    return wrInView && !wrPageHidden && document.visibilityState === 'visible' && navigator.onLine !== false;
}

function wrStopRadarRefreshTimer() {
    clearTimeout(wrRadarRefreshTimer);
    wrRadarRefreshTimer = null;
    wrRefreshRequest = null;
    wrStarted = false;
    wrRadarReady = false;
}

function wrScheduleRefresh(delay) {
    clearTimeout(wrRadarRefreshTimer);
    wrRadarRefreshTimer = setTimeout(wrRefreshRadar, delay);
}

function wrRefreshRadar() {
    if (!wrStarted || !wrVisible() || wrRefreshRequest) return;
    // Beim schnellen Wiederöffnen kann die vorherige Antwort noch unterwegs sein.
    if (Date.now() < wrReplyDeadline) {
        wrScheduleRefresh(wrReplyDeadline - Date.now());
        return;
    }
    const request = {};
    wrRefreshRequest = request;
    wrReplyDeadline = Date.now() + 15000;
    function failed() {
        if (wrRefreshRequest !== request) return;
        wrRefreshRequest = null;
        wrReplyDeadline = 0;
        wrRadarReady = false;
        wrStopAnimation();
        wrSetText('wr-frame-time', 'Verbindung unterbrochen · neuer Versuch…');
        wrScheduleRefresh([5000, 15000][wrFailures++] || WR_RADAR_REFRESH_MS);
    }
    // Symcon sendet die Radarantwort separat über handleMessage.
    wrRadarRefreshTimer = setTimeout(failed, 15000);
    try {
        const result = requestAction('RefreshRadar', true);
        if (result === false) failed();
        else Promise.resolve(result).then(value => { if (value === false) failed(); }, failed);
    } catch (error) { failed(); }
}

function wrUseRadarReply() {
    if (!wrStarted || !wrVisible()) return;
    wrRefreshRequest = null;
    wrFailures = 0;
    if (!wrRadarReady) wrSlowStartUntil = Date.now() + 3000;
    wrRadarReady = true;
    wrScheduleRefresh(Math.max(0, WR_RADAR_REFRESH_MS - (Date.now() - wrLastReply)));
    wrRenderRadar(wrLatestRadar);
    wrPump();
}

function wrStartRadarRefreshTimer() {
    if (!wrVisible() || wrStarted || wrRadarRefreshTimer !== null) return;
    wrStarted = true;
    wrInitMap(wrConfig);
    if (wrMap) wrMap.invalidateSize();
    const age = Date.now() - wrLastReply;
    if (wrLastReply !== null && age >= 0 && age < WR_RADAR_REFRESH_MS) wrUseRadarReply();
    else wrRefreshRadar();
}

function wrHandleRadarVisibilityChange() {
    if (wrVisible()) wrStartRadarRefreshTimer();
    else {
        wrStopRadarRefreshTimer();
        wrStopAnimation();
    }
}

function wrPlaceControlsOnPhone() {
    const root = document.getElementById('wetterradar-root');
    const controls = document.getElementById('wr-controls');
    const current = document.getElementById('wr-current');
    const debug = document.getElementById('wr-tile-debug');
    if (!root || !controls || !current) return;

    let positionFrame = null;

    function updateNow() {
        const rootRect = root.getBoundingClientRect();
        const isPhone = window.matchMedia('(max-width: 539px)').matches;
        const isSmall = window.matchMedia('(max-width: 700px)').matches;

        if (isPhone) {
            const currentRect = current.getBoundingClientRect();
            const controlsTop = Math.max(8, currentRect.bottom - rootRect.top + 3);
            controls.style.top = controlsTop + 'px';
        } else {
            controls.style.top = '10px';
        }

        if (debug) {
            if (isSmall) {
                const currentRect = current.getBoundingClientRect();
                const controlsRect = controls.getBoundingClientRect();
                const gap = 6;

                // MOBILE TILE-DEBUG FIX v2:
                // Linke Kante = linke Kante der Wetterdatenbox.
                // Obere Kante = obere Kante des Steuerfelds.
                // Rechte Kante endet vor dem Steuerfeld.
                const left = Math.max(8, Math.round(currentRect.left - rootRect.left));
                const top = Math.max(8, Math.round(controlsRect.top - rootRect.top));
                const controlsLeft = Math.round(controlsRect.left - rootRect.left);
                const availableWidth = Math.max(0, controlsLeft - left - gap);

                debug.style.setProperty('left', left + 'px', 'important');
                debug.style.setProperty('right', 'auto', 'important');
                debug.style.setProperty('top', top + 'px', 'important');
                debug.style.setProperty('min-width', '0', 'important');
                debug.style.setProperty('box-sizing', 'border-box', 'important');

                // Zuerst natürliche Textbreite ohne Umbruch bestimmen.
                debug.style.setProperty('width', 'max-content', 'important');
                debug.style.setProperty('max-width', 'none', 'important');
                debug.style.setProperty('white-space', 'nowrap', 'important');
                const naturalWidth = Math.ceil(debug.getBoundingClientRect().width);

                // Nur den tatsächlich benötigten Platz verwenden, jedoch nie ins Steuerfeld ragen.
                const finalWidth = Math.min(naturalWidth, availableWidth);
                debug.style.setProperty('width', Math.max(0, finalWidth) + 'px', 'important');
                debug.style.setProperty('max-width', Math.max(0, availableWidth) + 'px', 'important');
                debug.style.setProperty(
                    'white-space',
                    naturalWidth > availableWidth ? 'normal' : 'nowrap',
                    'important'
                );
                debug.style.setProperty('overflow-wrap', 'anywhere', 'important');
            } else {
                debug.style.removeProperty('right');
                debug.style.setProperty('top', '10px', 'important');
                debug.style.setProperty('left', '58px', 'important');
                debug.style.setProperty('width', 'max-content', 'important');
                debug.style.setProperty('max-width', 'min(240px, calc(100% - 68px))', 'important');
                debug.style.setProperty('white-space', 'nowrap', 'important');
                debug.style.removeProperty('overflow-wrap');
            }
        }

        if (wrMap && wrMap.invalidateSize) {
            setTimeout(function() { wrMap.invalidateSize(); }, 0);
        }
    }

    function update() {
        if (positionFrame !== null) {
            cancelAnimationFrame(positionFrame);
        }
        positionFrame = requestAnimationFrame(function() {
            positionFrame = null;
            updateNow();
        });
    }

    update();
    window.addEventListener('resize', update);
    window.addEventListener('orientationchange', update);

    try {
        const observer = new ResizeObserver(update);
        observer.observe(root);
        observer.observe(current);
        observer.observe(controls);
    } catch(e) {}

    if (debug) {
        try {
            new MutationObserver(update).observe(debug, {
                childList: true,
                subtree: true,
                characterData: true,
                attributes: true,
                attributeFilter: ['style', 'class']
            });
        } catch(e) {}
    }

    // Nach Aufbau und Schrift-/Layoutberechnung nochmals sicher positionieren.
    setTimeout(update, 0);
    setTimeout(update, 100);
    setTimeout(update, 300);
}


wrFollowTheme();
wrSetupControls();
wrHandlePayload(WR_INITIAL);
wrPlaceControlsOnPhone();

setInterval(() => {
    if (wrRadarReady && wrVisible() && wrRadarLayer && wrFrames.length) {
        wrShowStatus(wrRadarLayer, wrFrames[wrFrameIndex]);
    }
}, 30000);
document.addEventListener('visibilitychange', wrHandleRadarVisibilityChange);
window.addEventListener('offline', wrHandleRadarVisibilityChange);
window.addEventListener('online', wrHandleRadarVisibilityChange);
window.addEventListener('pagehide', () => {
    wrPageHidden = true;
    wrHandleRadarVisibilityChange();
});
window.addEventListener('pageshow', () => {
    wrPageHidden = false;
    wrHandleRadarVisibilityChange();
});
if ('IntersectionObserver' in window) {
    const observer = new IntersectionObserver(entries => {
        const entry = entries[entries.length - 1];
        wrInView = entry.isIntersecting && entry.intersectionRatio >= 0.01
            && entry.intersectionRect.width > 0 && entry.intersectionRect.height > 0;
        wrHandleRadarVisibilityChange();
    }, {threshold: 0.01});
    observer.observe(document.getElementById('wetterradar-root'));
}
wrHandleRadarVisibilityChange();

</script>
HTML;
    }

    // Zählt nur tatsächlich gesendete Anfragen dieser Instanz, ohne Cachetreffer.
    private function RainbowUsage(): array
    {
        $month = date('Y-m');
        $usage = json_decode($this->ReadAttributeString('RainbowUsage'), true);
        return ($usage['month'] ?? '') === $month ? $usage : [
            'month' => $month, 'tiles' => 0, 'snapshots' => 0, 'nowcasts' => 0
        ];
    }

    private function RainbowUsageLabel(): string
    {
        $usage = $this->RainbowUsage();
        $lines = [sprintf(
            'Rainbow-Abrufe dieser Instanz im Monat %s · Bilder %d · Standort %d · Snapshots %d',
            $usage['month'], $usage['tiles'], $usage['nowcasts'], $usage['snapshots']
        )];
        if (trim($this->ReadPropertyString('RainbowApiKey')) === '') {
            if ($this->ReadPropertyString('RadarProvider') === 'rainbow' || $this->ReadPropertyBoolean('EnableRainbowNowcast')) {
                $lines[] = 'Rainbow: API-Schlüssel fehlt';
            }
            return implode("\n", $lines);
        }
        foreach (['Snapshot', 'Bilder', 'Standort'] as $source) {
            $message = $this->GetBuffer('RainbowError' . $source);
            if ($message !== '') $lines[] = $source . ': ' . $message;
        }
        return implode("\n", $lines);
    }

    private function RainbowAccessError(string $source, array $response): string
    {
        // Nur eigene Texte an die Visualisierung senden, niemals die API-Antwort.
        $message = match ($response['status']) {
            401 => 'Rainbow: API-Schlüssel ungültig',
            403 => 'Rainbow: Zugriff verweigert – Tarif prüfen',
            429 => str_contains(strtolower($response['body']), 'quota_exceeded')
                ? 'Rainbow: Monatskontingent erschöpft'
                : 'Rainbow: Anfragelimit erreicht',
            default => ''
        };
        $name = 'RainbowError' . $source;
        if ($this->GetBuffer($name) !== $message) {
            $this->SetBuffer($name, $message);
            $this->UpdateFormField('RainbowUsageInfo', 'caption', $this->RainbowUsageLabel());
        }
        return $message;
    }

    private function CountRainbowRequest(string $type): void
    {
        $lock = 'RGR.Usage.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 2000)) return;
        try {
            $usage = $this->RainbowUsage();
            $usage[$type]++;
            $this->WriteAttributeString('RainbowUsage', json_encode($usage, JSON_THROW_ON_ERROR));
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ConfigureNowcast(): void
    {
        $this->SetTimerInterval('RainbowNowcast', 0);
        if (!$this->ReadPropertyBoolean('EnableRainbowNowcast')) {
            $this->SetBuffer('PointForecast', '');
            if (@$this->GetIDForIdent('ForecastValid')) {
                $this->SetValue('ForecastValid', false);
                $this->SetValue('ForecastStatus', 'Deaktiviert');
            }
            return;
        }

        $this->RegisterVariableBoolean('ForecastValid', 'Prognose gültig', '', 10);
        $this->RegisterVariableString('ForecastStatus', 'Prognosestatus', '', 20);
        $this->RegisterVariableBoolean('RainNow', 'Regen aktuell', '', 30);
        $this->RegisterVariableInteger('RainStart', 'Regenbeginn', '~UnixTimestamp', 40);
        $this->RegisterVariableInteger('RainIn', 'Regen in Minuten', '', 50);
        $this->RegisterVariableInteger('RainEnd', 'Regenende', '~UnixTimestamp', 60);
        $this->RegisterVariableInteger('RainDuration', 'Regendauer in Minuten', '', 70);
        $this->RegisterVariableFloat('PrecipMax', 'Max. Niederschlagsintensität (mm/h)', '', 80);
        $this->RegisterVariableFloat('PrecipAmount', 'Erwarteter Niederschlag (mm)', '', 90);
        $this->RegisterVariableString('PrecipType', 'Niederschlagsart', '', 100);
        $this->RegisterVariableInteger('ForecastUpdated', 'Letzter Prognoseabruf', '~UnixTimestamp', 110);
        $this->RegisterVariableInteger('ForecastUntil', 'Prognose bis', '~UnixTimestamp', 120);
        $this->ForecastUnavailable('Warte auf Prognose');
        $this->SetTimerInterval('RainbowNowcast', 1000);
    }

    public function UpdateNowcast(): void
    {
        if (!$this->ReadPropertyBoolean('EnableRainbowNowcast')) return;
        $lock = 'RGR.Nowcast.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 1)) return;
        try {
            $this->SetTimerInterval('RainbowNowcast', 60000);
            $this->RefreshPointForecast();
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function ForecastUnavailable(string $reason): void
    {
        // Letzte Messwerte erhalten. Ein Fehler ist keine Trockenmeldung.
        if ($this->GetValue('ForecastValid')) $this->SetValue('ForecastValid', false);
        if ($this->GetValue('ForecastStatus') !== $reason) $this->SetValue('ForecastStatus', $reason);
    }

    private function RefreshPointForecast(): void
    {
        $key = trim($this->ReadPropertyString('RainbowApiKey'));
        if ($key === '') {
            $this->ForecastUnavailable('Rainbow API-Key fehlt');
            return;
        }
        [$lat, $lon] = $this->GetLocation();
        if (!$this->HasValidCoordinates(['latitude' => $lat, 'longitude' => $lon])) {
            $this->ForecastUnavailable('Standort fehlt');
            return;
        }
        $point = sprintf('%.6F/%.6F', $lon, $lat);
        $source = hash('sha256', $point . '|' . $key);
        $now = time();
        $cache = json_decode($this->GetBuffer('PointForecast'), true);
        if (($cache['source'] ?? '') !== $source) $cache = [];
        if (($cache['next'] ?? 0) <= $now) {
            $this->CountRainbowRequest('nowcasts');
            $response = $this->HttpGetResult(
                'https://api.rainbow.ai/nowcast/v1/' . self::RAINBOW_LAYER . '/' . $point,
                ['Ocp-Apim-Subscription-Key: ' . $key], 10
            );
            if (!$this->ReadPropertyBoolean('EnableRainbowNowcast')) return;
            $status = $response['status'];
            $accessError = $this->RainbowAccessError('Standort', $response);
            $data = json_decode($response['body'], true);
            $rows = $status === 200 && !$response['error'] ? $this->ForecastRows($data['forecast'] ?? null, $now) : [];
            if (!$rows) {
                $cache = [
                    'source' => $source,
                    'error' => $accessError ?: match ($status) {
                        200 => 'Prognosedaten unvollständig',
                        0 => 'Rainbow nicht erreichbar',
                        default => 'Prognose nicht verfügbar (HTTP ' . $status . ')'
                    },
                    'next' => $now + (in_array($status, [401, 403, 429], true) ? 3600 : 300)
                ];
            } else {
                $ongoing = !empty($cache['rows']) && $this->GetValue('RainNow') &&
                    $this->GetValue('ForecastUntil') > $now && (!$this->GetValue('RainEnd') || $this->GetValue('RainEnd') > $now);
                $cache = ['source' => $source, 'rows' => $rows, 'first' => $ongoing ? $this->GetValue('RainStart') : 0,
                    'next' => $this->NextForecastRequest($rows, $now)];
                $this->SetValue('ForecastUpdated', $now);
            }
            $this->SetBuffer('PointForecast', json_encode($cache, JSON_THROW_ON_ERROR));
        }
        if (isset($cache['error'])) {
            $this->ForecastUnavailable($cache['error']);
            return;
        }
        $result = $this->ForecastValues($cache['rows'], $now);
        if (!$result) {
            $this->ForecastUnavailable('Prognose abgelaufen');
            return;
        }
        if ($result['RainNow'] && $cache['first'] && $result['RainStart'] === $cache['rows'][0][0]) {
            $result['RainStart'] = $cache['first'];
        }
        foreach ($result as $ident => $value) {
            if ($this->GetValue($ident) !== $value) $this->SetValue($ident, $value);
        }
        if (!$this->GetValue('ForecastValid')) {
            $this->SetValue('ForecastStatus', 'Aktuell');
            $this->SetValue('ForecastValid', true);
        }
    }

    // Kompakte, lückenlose Minutenreihe. Keine Koordinaten oder Schlüssel im Puffer.
    private function ForecastRows(mixed $items, int $now): array
    {
        if (!is_array($items) || !$items || count($items) > 241) return [];
        $rows = [];
        $previous = null;
        foreach ($items as $item) {
            $start = $item['timestampBegin'] ?? null;
            $end = $item['timestampEnd'] ?? null;
            $rate = $item['precipRate'] ?? null;
            $type = $item['precipType'] ?? null;
            if (!is_int($start) || !is_int($end) || $end <= $start || $end > $now + 14460 ||
                ($previous !== null && $previous !== $start) || !is_numeric($rate) ||
                !is_finite((float) $rate) || $rate < 0 ||
                !in_array($type, ['rain', 'mixed', 'snow', 'no_precipitation'], true)) return [];
            $previous = $end;
            if ($end > $now) $rows[] = [$start, $end, (float) $rate, $type];
        }
        return $rows && $rows[0][0] <= $now ? $rows : [];
    }

    private function NextForecastRequest(array $rows, int $now): int
    {
        $delay = 1800;
        foreach ($rows as [$start, $end, $rate, $type]) {
            if ($rate > 0 && $type !== 'no_precipitation') {
                $delay = $start <= $now + 1800 ? 300 : 900;
                break;
            }
        }
        return min($now + $delay, $rows[count($rows) - 1][1]);
    }

    private function ForecastValues(array $rows, int $now): array
    {
        $begin = $end = 0;
        $peak = $amount = 0.0;
        $kind = 'Kein Niederschlag';
        $types = ['rain' => 'Regen', 'mixed' => 'Mischregen', 'snow' => 'Schnee'];
        $until = $rows[count($rows) - 1][1];
        if ($until <= $now || $rows[0][0] > $now) return [];
        $run = 0;
        foreach ($rows as [$from, $to, $rate, $type]) {
            $wet = $rate > 0 && isset($types[$type]);
            $rain = $wet && ($type === 'rain' || $type === 'mixed');
            $run = $rain ? ($run ?: $from) : 0;
            if ($to <= $now) continue;
            if ($wet) {
                if ($kind === 'Kein Niederschlag') $kind = $types[$type];
                $peak = max($peak, $rate);
                $amount += $rate * ($to - max($from, $now)) / 3600;
            }
            if (!$begin && $rain) $begin = $run;
            if ($begin && !$end && !$rain) $end = $from;
        }
        $active = $begin > 0 && $begin <= $now;
        return [
            'RainStart' => $begin, 'RainEnd' => $end,
            'RainIn' => $begin ? max(0, (int) ceil(($begin - $now) / 60)) : -1,
            'RainDuration' => $end ? (int) ceil(($end - max($begin, $now)) / 60) : ($begin ? -1 : 0),
            'PrecipMax' => $peak, 'PrecipAmount' => round($amount, 3),
            'PrecipType' => $kind, 'ForecastUntil' => $until, 'RainNow' => $active
        ];
    }

    public function CheckRainbowConnection(): string
    {
        $apiKey = trim($this->ReadPropertyString('RainbowApiKey'));
        if ($apiKey === '') return "Rainbow: API-Key fehlt in der Modulkonfiguration.";

        $this->CountRainbowRequest('snapshots');
        $snapshot = $this->HttpGetResult(
            'https://api.rainbow.ai/tiles/v1/snapshot?layer=' . self::RAINBOW_LAYER,
            ['Ocp-Apim-Subscription-Key: ' . $apiKey, 'Cache-Control: no-cache'],
            10
        );
        $lines = ['Serverseitiger Rainbow-Verbindungstest', $this->DescribeRainbowResponse('Snapshot', $snapshot)];
        if ($snapshot['status'] !== 200 || $snapshot['error'] !== 0) return implode("\n", $lines);
        $data = json_decode($snapshot['body'], true);
        $timestamp = is_array($data) ? ($data['snapshot'] ?? null) : null;
        if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
            $lines[] = 'Snapshot-Antwort enthält keinen gültigen Zeitstempel.';
            return implode("\n", $lines);
        }
        $timestamp = (int) $timestamp;
        $lines[] = 'Datenzeit: ' . gmdate('Y-m-d H:i:s', $timestamp) . ' UTC';
        [$lat, $lon] = $this->GetLocation();
        $zoom = 7;
        $lat = max(-85.05112878, min(85.05112878, $lat));
        $lon = max(-180.0, min(180.0, $lon));
        $x = max(0, min(127, (int) floor(($lon + 180) / 360 * 128)));
        $radians = deg2rad($lat);
        $y = max(0, min(127, (int) floor((1 - log(tan($radians) + 1 / cos($radians)) / M_PI) / 2 * 128)));
        $url = str_replace(['{z}', '{x}', '{y}'], [(string) $zoom, (string) $x, (string) $y],
            $this->BuildRainbowTileUrl(self::RAINBOW_LAYER, $timestamp, 0, 8, $apiKey));
        $this->CountRainbowRequest('tiles');
        $tile = $this->HttpGetResult($url, [], 15);
        $lines[] = $this->DescribeRainbowResponse('Tile (Standort, Zoom 7)', $tile);
        if ($tile['status'] === 200 && $tile['error'] === 0) {
            if (str_starts_with($tile['body'], "\x89PNG\r\n\x1a\n") && @getimagesizefromstring($tile['body']) !== false) {
                $lines[] = 'PNG-Bild empfangen. Das bestätigt den API-Abruf, nicht Regen am Standort oder den Abruf im Browser.';
            } else {
                $lines[] = 'Fehler: Tile-Antwort ist kein gültiges PNG-Bild.';
            }
        }
        return implode("\n", $lines);
    }

    private function DescribeRainbowResponse(string $step, array $response): string
    {
        $reason = $response['error'] !== 0 ? 'Netzwerk-/TLS-/Timeoutfehler' : match ($response['status']) {
            200 => 'OK',
            401 => 'API-Schlüssel abgelehnt',
            403 => 'Zugriff verweigert; Berechtigungen/Tarif prüfen',
            404 => 'Frame oder Tile nicht verfügbar',
            429 => 'Anfragelimit erreicht',
            default => $response['status'] >= 500 ? 'Anbieterfehler' : 'Unerwartete Antwort'
        };
        return $step . ': HTTP ' . (int) $response['status'] . ' – ' . $reason;
    }

    public function UpdateWeather(): void
    {
        $this->SendDebug('UpdateWeather', 'Wetter-Aktualisierung gestartet', 0);
        $this->SendVisualizationMessage('weather', $this->BuildWeatherPayload());
    }

    public function UpdateRadar(): void
    {
        $provider = $this->ReadPropertyString('RadarProvider');
        $payload = $this->BuildRadarPayload();
        $signature = $this->BuildRadarFrameSignature($payload);
        $previousSignature = $this->ReadAttributeString('LastRadarFrameSignature');

        $cacheState = 'keine Frames';
        if ($signature !== '') {
            if ($signature === $previousSignature) {
                $cacheState = 'unverändert – vorhandene Browser-Layer werden aus dem Cache verwendet';
            } else {
                $cacheState = 'neuer Frame – nur neue Tiles bzw. HDF5-Daten werden geladen';
                $this->WriteAttributeString('LastRadarFrameSignature', $signature);
            }
        }

        $this->SendDebug(
            'UpdateRadar',
            'Provider=' . $provider . ', Status=' . $cacheState,
            0
        );

        $this->SendVisualizationMessage('radar', $payload);
    }

    public function ReloadHtml(): void
    {
        $this->SendVisualizationMessage('reload', [
            'config'  => $this->BuildClientConfig(),
            'weather' => $this->BuildWeatherPayload(),
            'radar'   => $this->InitialRadarPayload()
        ]);
    }

    private function SendVisualizationMessage(string $type, array $data): void
    {
        $payload = [
            'type' => $type,
            'data' => $data
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false) {
            $this->UpdateVisualizationValue($json);
        }
    }

    private function BuildClientConfig(): array
    {
        [$lat, $lon] = $this->GetLocation();
        $provider = $this->ReadPropertyString('RadarProvider');
        $radarMaxZoom = 18; // Höherer Kartenzoom vergrößert vorhandene Radardaten (Overzoom).
        $zoom = min(max(1, $this->ReadPropertyInteger('Zoom')), $radarMaxZoom);
        [$mapTileUrl, $mapAttribution, $subdomains, $openFreeMapStyle] = $this->GetMapStyle();

        return [
            'lat' => $lat,
            'lon' => $lon,
            'zoom' => $zoom,
            'radarProvider' => $provider,
            'radarMaxZoom' => $radarMaxZoom,
            'enableAutoplay' => $this->ReadPropertyBoolean('EnableAutoplay'),
            'showTileDebug' => $this->ReadPropertyBoolean('ShowTileDebug'),
            'legend' => $this->BuildRadarLegendPayload(),
            'radarPalette' => $this->GetRadarPalette(),
            'openFreeMapStyle' => $openFreeMapStyle,
            'mapTileUrl' => $mapTileUrl,
            'mapAttribution' => $mapAttribution,
            'mapSubdomains' => $subdomains
        ];
    }

    private function RefreshWeatherWatchRegistrations(): void
    {
        $oldIDs = json_decode($this->ReadAttributeString('WeatherWatchIDs'), true);
        if (!is_array($oldIDs)) {
            $oldIDs = [];
        }

        foreach (array_unique(array_map('intval', $oldIDs)) as $id) {
            if ($id > 0) {
                $this->UnregisterMessage($id, VM_UPDATE);
            }
        }

        $newIDs = $this->CollectWeatherWatchIDs();
        foreach ($newIDs as $id) {
            $this->RegisterMessage($id, VM_UPDATE);
        }

        $this->WriteAttributeString('WeatherWatchIDs', json_encode($newIDs, JSON_UNESCAPED_SLASHES));
    }

    private function CollectWeatherWatchIDs(): array
    {
        $owmInstID = $this->ReadPropertyInteger('OpenWeatherInstanceID');
        $ids = [];

        // Aktuelle Werte: eigene Variablen oder Fallback aus OpenWeather.
        $ids[] = $this->ResolveVariableID('TemperatureID', 'Temperature', $owmInstID);
        $ids[] = $this->ResolveVariableID('HumidityID', 'Humidity', $owmInstID);
        $ids[] = $this->ResolveVariableID('WindSpeedID', 'WindSpeed', $owmInstID);
        $ids[] = $this->ResolveVariableID('Rain1hID', 'Rain_1h', $owmInstID);
        $ids[] = $this->GetObjectIDByIdentSafe('Cloudiness', $owmInstID);

        // Forecast-Werte aus OpenWeather überwachen.
        if ($owmInstID > 0 && @IPS_ObjectExists($owmInstID)) {
            $count = (int) @IPS_GetProperty($owmInstID, 'daily_forecast_count');
            if ($count <= 0) {
                $count = 5;
            }

            $forecastIdents = [
                'DailyForecastBegin',
                'DailyForecastTemperatureMin',
                'DailyForecastTemperatureMax',
                'DailyForecastWindSpeed',
                'DailyForecastRain',
                'DailyForecastSnow',
                'DailyForecastConditionIcon',
                'DailyForecastConditions',
                'DailyForecastHumidity',
                'DailyForecastCloudiness'
            ];

            for ($i = 0; $i < $count; $i++) {
                $post = '_' . sprintf('%02d', $i);
                foreach ($forecastIdents as $identPrefix) {
                    $ids[] = $this->GetObjectIDByIdentSafe($identPrefix . $post, $owmInstID);
                }
            }
        }

        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static function (int $id): bool {
            return $id > 0;
        })));

        sort($ids);
        return $ids;
    }

    private function BuildRadarLegendPayload(): array
    {
        $provider = $this->ReadPropertyString('RadarProvider');

        $providerName = match ($provider) {
            'rainbow' => 'Rainbow',
            'meteoswiss' => 'MeteoSwiss',
            default => 'RainViewer',
        };

        $palette = $this->GetRadarPalette();
        $entries = [];
        foreach ([15, 20, 25, 30, 35, 40, 45, 50, 55, 60] as $dbz) {
            $rate = pow(pow(10, $dbz / 10) / $palette['zrA'], 1 / $palette['zrB']);
            $entries[] = [
                'color' => $palette['colors'][$dbz - $palette['dbzMin']],
                'label' => '≈ ' . number_format($rate, 1, ',', '') . ' mm/h'
            ];
        }

        return [
            'type' => 'entries',
            'provider' => $providerName,
            'entries' => $entries
        ];
    }

    private function GetRadarPalette(): array
    {
        return json_decode(file_get_contents(__DIR__ . '/radar-palette.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private function BuildWeatherPayload(): array
    {
        $owmInstID = $this->ReadPropertyInteger('OpenWeatherInstanceID');

        $temperatureID = $this->ResolveVariableID('TemperatureID', 'Temperature', $owmInstID);
        $humidityID = $this->ResolveVariableID('HumidityID', 'Humidity', $owmInstID);
        $windID = $this->ResolveVariableID('WindSpeedID', 'WindSpeed', $owmInstID);
        $rainID = $this->ResolveVariableID('Rain1hID', 'Rain_1h', $owmInstID);
        $cloudsID = $this->GetObjectIDByIdentSafe('Cloudiness', $owmInstID);

        return [
            'current' => [
                'temperature' => $this->GetFormattedValueSafe($temperatureID),
                'humidity' => $this->GetFormattedValueSafe($humidityID),
                'wind' => $this->GetFormattedValueSafe($windID),
                'rain' => $this->GetFormattedValueSafe($rainID),
                'clouds' => $this->GetFormattedValueSafe($cloudsID)
            ],
            'forecast' => $this->BuildForecastPayload($owmInstID),
            'updatedAt' => time()
        ];
    }

    private function BuildForecastPayload(int $owmInstID): array
    {
        if ($owmInstID <= 0 || !@IPS_ObjectExists($owmInstID)) {
            return [];
        }

        $count = 0;
        $location = @IPS_GetProperty($owmInstID, 'daily_forecast_count');
        if ($location !== false && $location !== '') {
            $count = (int) $location;
        }
        if ($count <= 0) {
            $count = 5;
        }

        $forecast = [];
        for ($i = 0; $i < $count; $i++) {
            $post = '_' . sprintf('%02d', $i);
            $beginID = $this->GetObjectIDByIdentSafe('DailyForecastBegin' . $post, $owmInstID);
            if ($beginID === 0) {
                continue;
            }

            $forecast[] = [
                'dt' => $this->GetValueIntegerSafe($beginID),
                'min' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastTemperatureMin' . $post, $owmInstID)),
                'max' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastTemperatureMax' . $post, $owmInstID)),
                'wind' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastWindSpeed' . $post, $owmInstID)),
                'rain' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastRain' . $post, $owmInstID)),
                'snow' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastSnow' . $post, $owmInstID)),
                'icon' => $this->GetValueStringSafe($this->GetObjectIDByIdentSafe('DailyForecastConditionIcon' . $post, $owmInstID)),
                'description' => $this->GetValueStringSafe($this->GetObjectIDByIdentSafe('DailyForecastConditions' . $post, $owmInstID)),
                'humidity' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastHumidity' . $post, $owmInstID)),
                'clouds' => $this->GetValueFloatSafe($this->GetObjectIDByIdentSafe('DailyForecastCloudiness' . $post, $owmInstID))
            ];
        }

        return $forecast;
    }

    private function BuildRadarFrameSignature(array $payload): string
    {
        $frames = $payload['frames'] ?? [];
        if (!is_array($frames) || count($frames) === 0) {
            return '';
        }

        $latest = $frames[count($frames) - 1];
        if (!is_array($latest)) {
            return '';
        }

        return hash('sha256', (string) ($payload['provider'] ?? '') . '|' .
            (string) ($latest['time'] ?? '') . '|' .
            json_encode($latest));
    }

    // Symcon erzeugt auch Kacheln ausserhalb des sichtbaren Bereichs.
    // Hier weder auf den Metadaten-Lock warten noch den Anbieter kontaktieren.
    private function InitialRadarPayload(): array
    {
        $provider = $this->ReadPropertyString('RadarProvider');
        if ($provider === 'rainbow' && trim($this->ReadPropertyString('RainbowApiKey')) === '') {
            return ['provider' => $provider, 'frames' => [], 'error' => 'Rainbow API-Key fehlt'];
        }
        $cached = json_decode($this->GetBuffer('RadarMetadata'), true);
        if (($cached['provider'] ?? '') === $provider && ($cached['updatedAt'] ?? 0) > time() - 60) {
            return $cached;
        }
        return ['provider' => $provider, 'frames' => []];
    }

    private function BuildRadarPayload(): array
    {
        $lock = 'RGR.Metadata.' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($lock, 5000)) {
            return ['provider' => $this->ReadPropertyString('RadarProvider'), 'frames' => [], 'error' => 'Aktualisierung läuft'];
        }
        try {
            $provider = $this->ReadPropertyString('RadarProvider');
            $cached = json_decode($this->GetBuffer('RadarMetadata'), true);
            if (($cached['provider'] ?? '') === $provider && ($cached['updatedAt'] ?? 0) > time() - 30) {
                return $cached;
            }
            $payload = $this->FetchRadarPayload();
            if (!empty($payload['frames']) && $provider === $this->ReadPropertyString('RadarProvider')) {
                $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $this->SetBuffer('RadarMetadata', strlen($json) <= 32768 ? $json : '');
            }
            return $payload;
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function FetchRadarPayload(): array
    {
        $provider = $this->ReadPropertyString('RadarProvider');
        if ($provider === 'rainbow') {
            return $this->BuildRainbowPayload();
        }
        if ($provider === 'meteoswiss') {
            return $this->BuildMeteoswissPayload();
        }

        return $this->BuildRainviewerPayload();
    }

    private function BuildRainviewerPayload(): array
    {
        $url = 'https://api.rainviewer.com/public/weather-maps.json';
        $json = $this->HttpGet($url, [], 10);
        $data = json_decode($json, true);

        if (!is_array($data) || !isset($data['host']) || !isset($data['radar']['past']) || !is_array($data['radar']['past'])) {
            $this->SendDebug(
                'BuildRainviewerPayload',
                'RainViewer API liefert ungültige oder unvollständige Daten.',
                0
            );
            return [
                'provider' => 'rainviewer',
                'host' => '',
                'frames' => [],
                'error' => 'Rainviewer-Daten ungültig'
            ];
        }

        $frames = [];
        foreach ($data['radar']['past'] as $frame) {
            if (is_int($frame['time'] ?? null) && $frame['time'] > 0 &&
                is_string($frame['path'] ?? null) && str_starts_with($frame['path'], '/')) {
                $frames[$frame['time']] = ['time' => $frame['time'], 'path' => $frame['path']];
            }
        }
        ksort($frames, SORT_NUMERIC);
        $this->SendDebug(
            'BuildRainviewerPayload',
            'RainViewer Frames geladen: ' . count($frames) .
            ', Host=' . (string) $data['host'],
            0
        );

        return [
            'provider' => 'rainviewer',
            'host' => (string) $data['host'],
            'frames' => array_values($frames),
            'updatedAt' => time()
        ];
    }

    private function BuildMeteoswissPayload(): array
    {
        $frames = [];
        $itemDate = '';
        $now = time();

        // Bei UTC-Tageswechsel mit dem Vortag auf zwei Stunden ergänzen.
        for ($daysBack = 0; $daysBack <= 2; $daysBack++) {
            $date = gmdate('Ymd', $now - ($daysBack * 86400));
            $url = 'https://data.geo.admin.ch/api/stac/v1/collections/' .
                'ch.meteoschweiz.ogd-radar-precip/items/' . $date . '-ch' .
                '?_=' . $now;
            $json = $this->HttpGet(
                $url,
                [
                    'Accept: application/geo+json, application/json',
                    'Cache-Control: no-cache',
                    'Pragma: no-cache'
                ],
                20
            );
            $candidate = json_decode($json, true);
            if (!is_array($candidate) || !isset($candidate['assets']) || !is_array($candidate['assets'])) {
                continue;
            }
            foreach ($this->ParseMeteoswissFrames($candidate['assets']) as $frame) {
                $frames[$frame['time']] = $frame;
            }
            if ($frames !== []) {
                if ($itemDate === '') $itemDate = $date;
                // Frühere Tage können ausserhalb des Zeitfensters nichts mehr beitragen.
                if (max(array_keys($frames)) - 7200 >= strtotime($date . ' UTC')) break;
            }
        }

        if ($frames === []) {
            $this->SendDebug('BuildMeteoswissPayload', 'Keine nutzbaren MeteoSwiss-RZC-Frames gefunden.', 0);
            return [
                'provider' => 'meteoswiss',
                'frames' => [],
                'error' => 'MeteoSwiss-Daten nicht erreichbar'
            ];
        }

        usort($frames, static function (array $a, array $b): int {
            return ((int) $a['time']) <=> ((int) $b['time']);
        });

        $cutoff = $frames[count($frames) - 1]['time'] - 7200;
        $frames = array_slice(array_filter($frames, static fn(array $f): bool => $f['time'] >= $cutoff), -25);

        $latestFrameTime = '-';
        if (!empty($frames)) {
            $latestFrame = $frames[count($frames) - 1];
            $latestFrameTime = gmdate('H:i:s', (int) $latestFrame['time']) . ' UTC';
        }

        $this->SendDebug(
            'BuildMeteoswissPayload',
            'MeteoSwiss RZC Frames geladen: ' . count($frames) .
            ', neuester Frame=' . $latestFrameTime .
            ', Tagesitem=' . $itemDate,
            0
        );

        return [
            'provider' => 'meteoswiss',
            'frames' => array_values($frames),
            'updatedAt' => time(),
            'attribution' => 'MeteoSwiss Open Data (CC BY)'
        ];
    }

    private function ParseMeteoswissFrames(array $assets): array
    {
        $frames = [];
        foreach ($assets as $name => $asset) {
            if (!is_string($name) || !preg_match('/^rzc(\d{2})(\d{3})(\d{2})(\d{2}).*\.h5$/i', $name, $match)) {
                continue;
            }
            if (!is_array($asset) || !isset($asset['href']) || !is_string($asset['href']) || $asset['href'] === '') {
                continue;
            }

            $year = 2000 + (int) $match[1];
            $dayOfYear = (int) $match[2];
            $hour = (int) $match[3];
            $minute = (int) $match[4];
            if ($hour > 23 || $minute > 59 || $dayOfYear < 1 || $dayOfYear > 365 + (int) checkdate(2, 29, $year)) continue;
            $base = gmmktime(0, 0, 0, 1, 1, $year);
            $timestamp = $base + (($dayOfYear - 1) * 86400) + ($hour * 3600) + ($minute * 60);

            $frames[] = [
                'time' => $timestamp,
                'url' => (string) $asset['href'],
                // Gesamtes RZC-Raster; wird im Browser von LV95 nach WGS84 umgerechnet.
                'bounds' => [[43.619, 2.68942], [49.3744, 12.4623]]
            ];
        }

        return $frames;
    }

    private function BuildRainbowPayload(): array
    {
        $apiKey = trim($this->ReadPropertyString('RainbowApiKey'));
        $layer = self::RAINBOW_LAYER;

        if ($apiKey === '') {
            $this->SendDebug(
                'BuildRainbowPayload',
                'Rainbow Snapshot ungültig oder API-Antwort fehlerhaft.',
                0
            );
            return [
                'provider' => 'rainbow',
                'frames' => [],
                'error' => 'Rainbow API-Key fehlt'
            ];
        }

        $this->CountRainbowRequest('snapshots');
        $snapshotUrl = 'https://api.rainbow.ai/tiles/v1/snapshot?layer=' . rawurlencode($layer);
        $response = $this->HttpGetResult(
            $snapshotUrl,
            [
                'Ocp-Apim-Subscription-Key: ' . $apiKey,
                'Cache-Control: no-cache',
                'Pragma: no-cache'
            ],
            10
        );
        $accessError = $this->RainbowAccessError('Snapshot', $response);
        $data = !$response['error'] && $response['status'] === 200 ? json_decode($response['body'], true) : null;
        $snapshot = (is_array($data) && isset($data['snapshot'])) ? (int) $data['snapshot'] : 0;

        if ($snapshot <= 0) {
            $this->SendDebug(
                'BuildRainbowPayload',
                'Rainbow Snapshot ungültig oder API-Antwort fehlerhaft.',
                0
            );

            return [
                'provider' => 'rainbow',
                'frames' => [],
                'error' => $accessError ?: 'Rainbow Snapshot ungültig'
            ];
        }

        $pastSteps = range(-7200, -600, 600);
        // Rainbow unterstützt Zukunftsframes in 10-Minuten-Schritten bis maximal 4 Stunden.
        $forecastHours = max(1, min(4, $this->ReadPropertyInteger('RainbowForecastHours')));
        $forecastSteps = range(0, $forecastHours * 3600, 600);
        $frames = [];

        foreach ($pastSteps as $step) {
            $frameSnapshot = $snapshot + $step;
            $frames[] = [
                'time' => $frameSnapshot,
                'snapshot' => $frameSnapshot, 'offset' => 0
            ];
        }

        foreach ($forecastSteps as $step) {
            $frames[] = [
                'time' => $snapshot + $step,
                'snapshot' => $snapshot, 'offset' => $step
            ];
        }

        $this->SendDebug(
            'BuildRainbowPayload',
            'Rainbow Snapshot=' . $snapshot . ', Layer=' . $layer . ', Color=8' .
            ', Zukunft=' . $forecastHours . ' h, Frames=' . count($frames),
            0
        );

        return [
            'provider' => 'rainbow',
            'snapshot' => $snapshot,
            'frames' => $frames,
            'updatedAt' => time()
        ];
    }

    // Nur freigegebene Frames der aktuellen Instanz bedienen. Der Browser liefert keine URL.
    // Die Visu erhält sofort die Bestätigung. Die Daten folgen über handleMessage.
    private function QueueRadarRequest(?string $tile): void
    {
        $params = ['RadarID' => $this->InstanceID];
        $script = 'RGR_UpdateRadar($_IPS["RadarID"]);';
        if ($tile !== null) {
            if (strlen($tile) > 512) return;
            $request = json_decode($tile, true);
            if (!is_array($request) || !is_string($request['id'] ?? null) ||
                !preg_match('/^[a-z0-9-]{1,64}$/D', $request['id'])) return;
            $params['RadarTile'] = $tile;
            $script = 'RGR_SendRainbowTile($_IPS["RadarID"], $_IPS["RadarTile"]);';
        }

        try {
            if (IPS_RunScriptTextEx($script, $params)) return;
        } catch (Throwable $e) {
            // Ein fehlgeschlagener Start darf keinen synchronen HTTP-Abruf auslösen.
        }
        $this->SendDebug('Radar', 'Hintergrundabruf konnte nicht gestartet werden', 0);
        if ($tile !== null) {
            $this->SendVisualizationMessage('tile', ['id' => $request['id'], 'status' => 503]);
        } else {
            $this->SendVisualizationMessage('radar', [
                'provider' => $this->ReadPropertyString('RadarProvider'),
                'frames' => [], 'error' => 'Radarabruf momentan nicht verfügbar'
            ]);
        }
    }

    public function SendRainbowTile(string $value): void
    {
        $request = json_decode($value, true);
        if (!is_array($request) || !is_string($request['id'] ?? null) ||
            !preg_match('/^[a-z0-9-]{1,64}$/D', $request['id'])) {
            return;
        }
        try {
            $result = $this->GetRainbowTile($request);
        } catch (Throwable $e) {
            $result = ['status' => 502];
        }
        $this->SendVisualizationMessage('tile', ['id' => $request['id']] + $result);
    }

    private function GetRainbowTile(array $request): array
    {
        $key = trim($this->ReadPropertyString('RainbowApiKey'));
        if ($key === '' || $this->ReadPropertyString('RadarProvider') !== 'rainbow') {
            return ['status' => 403];
        }
        foreach (['snapshot', 'offset', 'z', 'x', 'y'] as $field) {
            if (!is_int($request[$field] ?? null) || $request[$field] < 0) return ['status' => 400];
        }
        $zoom = $request['z'];
        if ($zoom > 12 || max($request['x'], $request['y']) >= (1 << $zoom)) return ['status' => 400];
        $metadata = json_decode($this->GetBuffer('RadarMetadata'), true);
        $allowed = false;
        foreach ($metadata['frames'] ?? [] as $frame) {
            if (($frame['snapshot'] ?? null) === $request['snapshot'] && $frame['offset'] === $request['offset']) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed || ($metadata['updatedAt'] ?? 0) < time() - 1200) return ['status' => 409];

        $url = strtr($this->BuildRainbowTileUrl(self::RAINBOW_LAYER, $request['snapshot'], $request['offset'], 8, $key),
            ['{z}' => (string) $zoom, '{x}' => (string) $request['x'], '{y}' => (string) $request['y']]);
        $hash = hash('sha256', $url);
        // 16 Plätze à 4 KiB inklusive JSON. Grössere PNGs nur an die Kachel weitergeben.
        $slot = 'PNG.' . $hash[0];
        $lock = 'RGR.' . $this->InstanceID . '.' . $slot;
        if (!IPS_SemaphoreEnter($lock, 3000)) return ['status' => 503];
        try {
            $cached = json_decode($this->GetBuffer($slot), true);
            if (($cached['hash'] ?? '') === $hash && $cached['expires'] > time()) {
                return ['status' => 200, 'png' => $cached['png']];
            }
            if ((int) $this->GetBuffer('RainbowPause') > time()) {
                return ['status' => 429, 'message' => $this->GetBuffer('RainbowErrorBilder')];
            }
            $this->CountRainbowRequest('tiles');
            $response = $this->HttpGetResult($url, [], 10);
            $accessError = $this->RainbowAccessError('Bilder', $response);
            if ($response['status'] === 429) $this->SetBuffer('RainbowPause', (string) (time() + 60));
            if ($accessError !== '') return ['status' => $response['status'], 'message' => $accessError];
            if ($response['error']) return ['status' => 502];
            if ($response['status'] !== 200) return ['status' => $response['status'] ?: 502];
            $body = $response['body'];
            if (!str_starts_with($body, "\x89PNG\r\n\x1a\n") || !@getimagesizefromstring($body)) return ['status' => 502];
            $png = base64_encode($body);
            $entry = json_encode(['hash' => $hash, 'expires' => time() + 900, 'png' => $png], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (strlen($entry) <= 4096) $this->SetBuffer($slot, $entry);
            return ['status' => 200, 'png' => $png];
        } finally {
            IPS_SemaphoreLeave($lock);
        }
    }

    private function BuildRainbowTileUrl(string $layer, int $snapshot, int $forecastTime, int|string $color, string $apiKey): string
    {
        return 'https://api.rainbow.ai/tiles/v1/' . rawurlencode($layer) . '/' . $snapshot . '/' . $forecastTime . '/{z}/{x}/{y}?color=' . $color . '&token=' . rawurlencode($apiKey);
    }

    private function ResolveVariableID(string $propertyName, string $fallbackIdent, int $fallbackParentID): int
    {
        $configuredID = $this->ReadPropertyInteger($propertyName);
        if ($configuredID > 0 && @IPS_ObjectExists($configuredID)) {
            return $configuredID;
        }

        return $this->GetObjectIDByIdentSafe($fallbackIdent, $fallbackParentID);
    }

    private function GetObjectIDByIdentSafe(string $ident, int $parentID): int
    {
        if ($parentID <= 0 || !@IPS_ObjectExists($parentID)) {
            return 0;
        }

        $id = @IPS_GetObjectIDByIdent($ident, $parentID);
        return ($id === false) ? 0 : (int) $id;
    }

    private function GetFormattedValueSafe(int $id): string
    {
        if ($id <= 0 || !@IPS_ObjectExists($id)) {
            return '–';
        }

        $value = @GetValueFormatted($id);
        return ($value === false) ? '–' : (string) $value;
    }

    private function GetValueIntegerSafe(int $id): int
    {
        if ($id <= 0 || !@IPS_ObjectExists($id)) {
            return 0;
        }
        return (int) @GetValue($id);
    }

    private function GetValueFloatSafe(int $id): float
    {
        if ($id <= 0 || !@IPS_ObjectExists($id)) {
            return 0.0;
        }
        return (float) @GetValue($id);
    }

    private function GetValueStringSafe(int $id): string
    {
        if ($id <= 0 || !@IPS_ObjectExists($id)) {
            return '';
        }
        return (string) @GetValue($id);
    }

    private function GetLocation(): array
    {
        // 1. Standort aus der gewählten OpenWeatherOneCall-Instanz verwenden.
        $owmInstID = $this->ReadPropertyInteger('OpenWeatherInstanceID');
        if ($owmInstID > 0 && @IPS_ObjectExists($owmInstID)) {
            $locationJson = @IPS_GetProperty($owmInstID, 'location');
            $location = json_decode((string) $locationJson, true);

            if ($this->HasValidCoordinates($location)) {
                $this->SendDebug('GetLocation', 'Standort aus OpenWeatherOneCall verwendet.', 0);
                return [(float) $location['latitude'], (float) $location['longitude']];
            }

            $this->SendDebug(
                'GetLocation',
                'OpenWeatherOneCall enthält keine gültige Location. Symcon SelectLocation wird verwendet.',
                0
            );
        } else {
            $this->SendDebug(
                'GetLocation',
                'Keine OpenWeatherOneCall-Instanz gewählt. Symcon SelectLocation wird verwendet.',
                0
            );
        }

        // 2. Fallback auf die Symcon-Kerninstanz "SelectLocation".
        $selectLocationIDs = @IPS_GetInstanceListByModuleID(
            '{45E97A63-F870-408A-B259-2933F7EABF74}'
        );

        if (is_array($selectLocationIDs) && count($selectLocationIDs) > 0) {
            $selectLocationID = (int) $selectLocationIDs[0];
            $locationJson = @IPS_GetProperty($selectLocationID, 'Location');
            $location = json_decode((string) $locationJson, true);

            if ($this->HasValidCoordinates($location)) {
                $this->SendDebug(
                    'GetLocation',
                    'Standort aus Symcon SelectLocation ID ' . $selectLocationID . ' verwendet: ' .
                    $location['latitude'] . ', ' . $location['longitude'],
                    0
                );

                return [(float) $location['latitude'], (float) $location['longitude']];
            }

            $this->SendDebug(
                'GetLocation',
                'SelectLocation ID ' . $selectLocationID . ' enthält keine gültigen Koordinaten. Location=' .
                (string) $locationJson,
                0
            );
        } else {
            $this->SendDebug(
                'GetLocation',
                'Keine Symcon SelectLocation-Instanz mit der erwarteten GUID gefunden.',
                0
            );
        }

        return [0.0, 0.0];
    }

    private function HasValidCoordinates(mixed $location): bool
    {
        if (!is_array($location) ||
            !array_key_exists('latitude', $location) ||
            !array_key_exists('longitude', $location) ||
            !is_numeric($location['latitude']) ||
            !is_numeric($location['longitude'])) {
            return false;
        }

        $latitude = (float) $location['latitude'];
        $longitude = (float) $location['longitude'];

        if ($latitude < -90.0 || $latitude > 90.0 ||
            $longitude < -180.0 || $longitude > 180.0) {
            return false;
        }

        return !($latitude === 0.0 && $longitude === 0.0);
    }

    private function SelectedMapStyle(): string
    {
        $style = $this->ReadPropertyString('MapStyle');
        return in_array($style, ['ofm-auto', 'ofm-dark', 'ofm-fiord'], true) ? 'ofm-positron' : $style;
    }

    private function GetMapStyle(): array
    {
        $mapStyles = [
            'street' => [
                'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Street_Map/MapServer/tile/{z}/{y}/{x}',
                'attribution' => '&copy; Esri, HERE, Garmin, FAO, NOAA, USGS, OpenStreetMap contributors'
            ],
            'topo' => [
                'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Topo_Map/MapServer/tile/{z}/{y}/{x}',
                'attribution' => '&copy; Esri, HERE, Garmin, FAO, NOAA, USGS, OpenStreetMap contributors'
            ],
            'natgeo' => [
                'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/NatGeo_World_Map/MapServer/tile/{z}/{y}/{x}',
                'attribution' => '&copy; Esri, National Geographic, Garmin, HERE, UNEP-WCMC, USGS, NASA, ESA, METI, NRCAN, GEBCO, NOAA, increment P Corp.'
            ],
            'satellite' => [
                'url' => 'https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}',
                'attribution' => '&copy; Esri, Maxar, Earthstar Geographics, and the GIS User Community'
            ],
            'hot' => [
                'url' => 'https://{s}.tile.openstreetmap.fr/hot/{z}/{x}/{y}.png',
                'attribution' => '&copy; OpenStreetMap contributors, Tiles style by Humanitarian OpenStreetMap Team hosted by OpenStreetMap France',
                'subdomains' => ['a', 'b', 'c']
            ],
            'osmfr' => [
                'url' => 'https://{s}.tile.openstreetmap.fr/osmfr/{z}/{x}/{y}.png',
                'attribution' => '&copy; OpenStreetMap contributors, Tiles style by OpenStreetMap France',
                'subdomains' => ['a', 'b', 'c']
            ],
            'opentopo' => [
                'url' => 'https://{s}.tile.opentopomap.org/{z}/{x}/{y}.png',
                'attribution' => '&copy; OpenStreetMap contributors, SRTM | Kartendarstellung: &copy; OpenTopoMap',
                'subdomains' => ['a', 'b', 'c']
            ]
        ];

        $style = $this->SelectedMapStyle();
        $vector = str_starts_with($style, 'ofm-') ? substr($style, 4) : null;
        if (!isset($mapStyles[$style])) {
            $style = 'street';
        }

        return [
            $mapStyles[$style]['url'],
            $mapStyles[$style]['attribution'],
            $mapStyles[$style]['subdomains'] ?? [],
            isset(self::OPEN_FREE_MAP[$vector]) ? $vector : null
        ];
    }

    private function HttpGet(string $url, array $headers = [], int $timeout = 10): string
    {
        $response = $this->HttpGetResult($url, $headers, $timeout);
        if ($response['status'] < 200 || $response['status'] >= 300 || $response['error'] !== 0) {
            // Keine Queryparameter/Schlüssel in Diagnoseausgaben übernehmen.
            $safeUrl = (string) parse_url($url, PHP_URL_SCHEME) . '://' .
                (string) parse_url($url, PHP_URL_HOST) . (string) parse_url($url, PHP_URL_PATH);
            $this->SendDebug('HttpGet', 'HTTP=' . $response['status'] . ' Transport=' . $response['error'] . ' URL=' . $safeUrl, 0);
            return '';
        }
        return $response['body'];
    }

    protected function HttpGetResult(string $url, array $headers = [], int $timeout = 10): array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => 'IP-Symcon Wetterradar HTML-SDK',
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_HTTPHEADER => $headers
            ]);
            $result = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $error = curl_errno($ch);
            curl_close($ch);
            return ['status' => $status, 'error' => $error, 'body' => $result === false ? '' : (string) $result];
        }

        $context = stream_context_create([
            'http' => [
                'timeout' => $timeout,
                'ignore_errors' => true,
                'follow_location' => 0,
                'header' => implode("\r\n", array_merge(['User-Agent: IP-Symcon Wetterradar HTML-SDK'], $headers))
            ]
        ]);
        $result = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $match)) $status = (int) $match[1];
        }
        return ['status' => $status, 'error' => $result === false ? 1 : 0, 'body' => $result === false ? '' : (string) $result];
    }
}
