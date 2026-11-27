<?php
namespace Authwave\Admin\Dashboard;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

readonly class ActiveUserHistory {
	public int $peak;
	public int $current;
	public string $asOf;
	/** @var list<string> */
	public array $labels;
	/** @var list<array{name: string, count: int, from: string, to: string, values: list<int>, times: list<string>}> */
	public array $series;
	/** @var list<int> */
	private array $eventTimes;
	/** @var list<int> */
	private array $eventCounts;

	/** @param array<int, int> $events Changes in distinct logged-in users at each timestamp. */
	public function __construct(array $events, DateTimeImmutable $now, public string $period = "7d") {
		$days = match($period) {
			"24h" => 1, "7d" => 7, "30d" => 30,
			default => throw new InvalidArgumentException("Choose a valid active-user period."),
		};
		$now = $now->setTimezone(new DateTimeZone("UTC"));
		$this->asOf = $now->format(DATE_ATOM);
		ksort($events, SORT_NUMERIC);
		$times = $counts = [];
		$count = $peak = 0;
		foreach($events as $time => $change) {
			$count += $change;
			$times []= $time;
			$counts []= $count;
			if($time <= $now->getTimestamp()) {
				$peak = max($peak, $count);
			}
		}
		$this->eventTimes = $times;
		$this->eventCounts = $counts;
		$this->peak = $peak;
		$this->current = $this->countAt($now->getTimestamp());
		$duration = $days * 86400;
		$step = $days === 30 ? 14400 : 3600;
		$labels = $series = [];
		foreach(["Current period", "Previous period", "Two periods ago"] as $index => $name) {
			$end = $now->getTimestamp() - $index * $duration;
			$values = $dates = [];
			for($time = $end - $duration; $time <= $end; $time += $step) {
				$values []= $this->countAt($time);
				$dates []= gmdate(DATE_ATOM, $time);
				if($index === 0) {
					$labels []= gmdate($days === 1 ? "H:i" : "j M H:i", $time);
				}
			}
			$series []= ["name" => $name, "count" => $this->countAt($end),
				"from" => gmdate(DATE_ATOM, $end - $duration), "to" => gmdate(DATE_ATOM, $end),
				"values" => $values, "times" => $dates];
		}
		$this->labels = $labels;
		$this->series = $series;
	}

	private function countAt(int $time):int {
		$low = 0;
		$high = count($this->eventTimes) - 1;
		$found = -1;
		while($low <= $high) {
			$middle = intdiv($low + $high, 2);
			if($this->eventTimes[$middle] <= $time) {
				$found = $middle;
				$low = $middle + 1;
			}
			else {
				$high = $middle - 1;
			}
		}
		return $found < 0 ? 0 : $this->eventCounts[$found];
	}
}
