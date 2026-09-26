<?php

namespace Sharesl\Original\Ga4\Ranking;

if (!defined('ABSPATH')) {
  exit;
}

use Google\Analytics\Data\V1beta\Client\BetaAnalyticsDataClient;
use Google\Analytics\Data\V1beta\DateRange;
use Google\Analytics\Data\V1beta\Dimension;
use Google\Analytics\Data\V1beta\Filter;
use Google\Analytics\Data\V1beta\Filter\StringFilter;
use Google\Analytics\Data\V1beta\Filter\StringFilter\MatchType;
use Google\Analytics\Data\V1beta\FilterExpression;
use Google\Analytics\Data\V1beta\FilterExpressionList;
use Google\Analytics\Data\V1beta\Metric;
use Google\Analytics\Data\V1beta\OrderBy;
use Google\Analytics\Data\V1beta\OrderBy\MetricOrderBy;
use Google\Analytics\Data\V1beta\RunReportRequest;

/**
 * GA4 Data API を呼び出し、生のレポート行（pagePath / screenPageViews）を返すクラス。
 * 投稿の解決やキャッシュへの保存は呼び出し側（RankingCache）が行う。
 */
class Ga4Client
{
  /**
   * @param array<string,mixed> $credentials 復号済みのサービスアカウントJSON（連想配列）
   * @param string $property_id GA4プロパティID
   * @param array{start_date:string,url_filter:string,hostname:string,limit:int,timeout:int} $args
   * @return array<int,array{page_path:string,pv:int}>
   * @throws \Throwable API呼び出しやクライアント生成に失敗した場合
   */
  public function fetch(array $credentials, string $property_id, array $args): array
  {
    $autoload = self::autoload_path();
    if ($autoload === '') {
      throw new \RuntimeException('依存ライブラリ（vendor/autoload.php）が見つかりません。composer install を実行してください。');
    }
    require_once $autoload;

    $client = new BetaAnalyticsDataClient([
      'credentials' => $credentials,
    ]);

    try {
      $request = new RunReportRequest([
        'property' => 'properties/' . $property_id,
        'date_ranges' => [
          new DateRange([
            'start_date' => $args['start_date'],
            'end_date' => 'yesterday',
          ]),
        ],
        'dimensions' => [
          new Dimension(['name' => 'pagePath']),
        ],
        'metrics' => [
          new Metric(['name' => 'screenPageViews']),
        ],
        'dimension_filter' => $this->build_dimension_filter($args['url_filter'], $args['hostname']),
        'order_bys' => [
          new OrderBy([
            'metric' => new MetricOrderBy(['metric_name' => 'screenPageViews']),
            'desc' => true,
          ]),
        ],
        'limit' => $args['limit'],
      ]);

      $timeout_millis = max(1, (int) $args['timeout']) * 1000;
      $response = $client->runReport($request, [
        'retrySettings' => [
          'totalTimeoutMillis' => $timeout_millis,
          'noRetriesRpcTimeoutMillis' => $timeout_millis,
        ],
      ]);
    } finally {
      $client->close();
    }

    $rows = [];
    foreach ($response->getRows() as $row) {
      $dimension_values = $row->getDimensionValues();
      $metric_values = $row->getMetricValues();
      if (empty($dimension_values) || empty($metric_values)) {
        continue;
      }

      $rows[] = [
        'page_path' => (string) $dimension_values[0]->getValue(),
        'pv' => (int) $metric_values[0]->getValue(),
      ];
    }

    return $rows;
  }

  private function build_dimension_filter(string $url_filter, string $hostname): ?FilterExpression
  {
    $filters = [];

    if ($url_filter !== '') {
      $filters[] = new FilterExpression([
        'filter' => new Filter([
          'field_name' => 'pagePath',
          'string_filter' => new StringFilter([
            'match_type' => MatchType::BEGINS_WITH,
            'value' => $url_filter,
          ]),
        ]),
      ]);
    }

    if ($hostname !== '') {
      $filters[] = new FilterExpression([
        'filter' => new Filter([
          'field_name' => 'hostName',
          'string_filter' => new StringFilter([
            'match_type' => MatchType::EXACT,
            'value' => $hostname,
          ]),
        ]),
      ]);
    }

    if ($filters === []) {
      return null;
    }

    if (count($filters) === 1) {
      return $filters[0];
    }

    return new FilterExpression([
      'and_group' => new FilterExpressionList([
        'expressions' => $filters,
      ]),
    ]);
  }

  private static function autoload_path(): string
  {
    $path = dirname(__DIR__) . '/vendor/autoload.php';
    return is_readable($path) ? $path : '';
  }
}
