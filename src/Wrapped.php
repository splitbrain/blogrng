<?php

namespace splitbrain\blogrng;

class Wrapped {


    protected DataBase $db;

    public function __construct()
    {
        $fm = new FeedManager();
        $this->db = $fm->db();
    }


    public function all($year): array
    {
        return [
            'allFeeds' => $this->allFeeds(),
            'newFeeds' => $this->newFeeds($year),
            'newPosts' => $this->newPosts($year),
            'feedsWithNoPosts' => $this->feedsWithNoPosts($year),
            'lastYearFeedsWithNoPosts' => $this->lastYearFeedsWithNoPosts($year),
            'thisYearFeedsWithErrors' => $this->thisYearsFeedsWithErrors($year),
            'overallFeedsWithErrors' => $this->overallFeedsWithErrors()
        ];
    }

    /**
     * Get the time window to wrap up for the given year
     *
     * A finished year uses the calendar year. An unfinished year uses the last 365 days up to now,
     * so that all months are complete.
     *
     * @param int $year The year to wrap up
     * @return int[] Start (inclusive) and end (exclusive) as UTC timestamps
     */
    public function window(int $year): array
    {
        $start = gmmktime(0, 0, 0, 1, 1, $year);
        $end = gmmktime(0, 0, 0, 1, 1, $year + 1);
        if ($end > time()) {
            $end = time();
            $start = $end - 365 * 24 * 60 * 60;
        }
        return [$start, $end];
    }

    /**
     * Collect all statistics for the given time window
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return array Statistics keyed by name
     */
    public function range(int $start, int $end): array
    {
        $counts = $this->postCounts($start, $end);
        $days = ($end - $start) / (24 * 60 * 60);

        $weekdays = $this->postsPerWeekday($start, $end);
        $months = $this->postsPerMonth($start, $end);

        return [
            'allFeeds' => $this->allFeeds(),
            'newFeeds' => $this->newFeedsInRange($start, $end),
            'posts' => array_sum($counts),
            'blogs' => count($counts),
            'medianPosts' => $counts ? $counts[intdiv(count($counts), 2)] : 0,
            'singlePostBlogs' => count(array_filter($counts, fn($n) => $n === 1)),
            'dailyBlogs' => count(array_filter($counts, fn($n) => $n > $days)),
            'comebacks' => $this->comebacks($start, $end),
            'busiestWeekday' => array_search(max($weekdays), $weekdays),
            'quietestWeekday' => array_search(min($weekdays), $weekdays),
            'busiestMonth' => array_search(max($months), $months),
            'quietestMonth' => array_search(min($months), $months),
            'busiestDay' => $this->busiestDay($start, $end),
        ];
    }

    /**
     * Count the working feeds that were added in the given time window
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return int
     */
    public function newFeedsInRange(int $start, int $end): int
    {
        $sql = "SELECT COUNT(*)
                  FROM feeds
                 WHERE added >= ? AND added < ?
                   AND errors = 0";
        return (int)$this->db->queryValue($sql, [$start, $end]);
    }

    /**
     * Get the number of posts of each blog that posted in the given time window
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return int[] Post counts, sorted from low to high
     */
    public function postCounts(int $start, int $end): array
    {
        $sql = "SELECT COUNT(*) AS cnt
                  FROM items
                 WHERE published >= ? AND published < ?
              GROUP BY feedid
              ORDER BY cnt";
        $rows = $this->db->queryAll($sql, [$start, $end]);
        return array_map(fn($row) => (int)$row['cnt'], $rows);
    }

    /**
     * Count the blogs that posted in the given time window after a silence of the same length
     *
     * Only blogs that posted before the silence are counted.
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return int
     */
    public function comebacks(int $start, int $end): int
    {
        $silence = $start - ($end - $start);
        $sql = "SELECT COUNT(DISTINCT feedid)
                  FROM items
                 WHERE published >= ? AND published < ?
                   AND feedid NOT IN (SELECT feedid FROM items WHERE published >= ? AND published < ?)
                   AND feedid IN (SELECT feedid FROM items WHERE published < ?)";
        return (int)$this->db->queryValue($sql, [$start, $end, $silence, $start, $silence]);
    }

    /**
     * Count the posts per weekday in the given time window
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return int[] Post counts keyed by English weekday name
     */
    public function postsPerWeekday(int $start, int $end): array
    {
        $names = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $result = array_fill_keys($names, 0);

        $sql = "SELECT strftime('%w', published, 'unixepoch') AS day, COUNT(*) AS cnt
                  FROM items
                 WHERE published >= ? AND published < ?
              GROUP BY day";
        foreach ($this->db->queryAll($sql, [$start, $end]) as $row) {
            $result[$names[(int)$row['day']]] = (int)$row['cnt'];
        }
        return $result;
    }

    /**
     * Count the posts per month in the given time window
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return int[] Post counts keyed by English month name
     */
    public function postsPerMonth(int $start, int $end): array
    {
        $result = [];
        for ($month = 1; $month <= 12; $month++) {
            $result[gmdate('F', gmmktime(0, 0, 0, $month, 1, 2000))] = 0;
        }

        $sql = "SELECT strftime('%m', published, 'unixepoch') AS month, COUNT(*) AS cnt
                  FROM items
                 WHERE published >= ? AND published < ?
              GROUP BY month";
        foreach ($this->db->queryAll($sql, [$start, $end]) as $row) {
            $result[array_keys($result)[(int)$row['month'] - 1]] = (int)$row['cnt'];
        }
        return $result;
    }

    /**
     * Find the day with the most posts in the given time window
     *
     * Only days in the same year as the end of the window are used.
     *
     * @param int $start Start of the window (inclusive) as UTC timestamp
     * @param int $end End of the window (exclusive) as UTC timestamp
     * @return array The date as UTC timestamp ('day') and the number of posts ('cnt')
     */
    public function busiestDay(int $start, int $end): array
    {
        $start = max($start, gmmktime(0, 0, 0, 1, 1, (int)gmdate('Y', $end - 1)));
        $sql = "SELECT strftime('%s', date(published, 'unixepoch')) AS day, COUNT(*) AS cnt
                  FROM items
                 WHERE published >= ? AND published < ?
              GROUP BY day
              ORDER BY cnt DESC
                 LIMIT 1";
        $row = $this->db->queryRecord($sql, [$start, $end]);
        return ['day' => (int)($row['day'] ?? 0), 'cnt' => (int)($row['cnt'] ?? 0)];
    }

    public function allFeeds(): int
    {
        $sql = "SELECT COUNT(*) as cnt 
                  FROM feeds
                 WHERE errors = 0";
        return (int) $this->db->queryValue($sql);
    }

    public function newFeeds(int $year): int
    {
        $sql = "SELECT COUNT(*) as cnt
                  FROM feeds
                 WHERE strftime('%Y', datetime(added, 'unixepoch')) = ?
                   AND errors = 0";
        return (int) $this->db->queryValue($sql, [$year]);
    }

    public function newPosts(int $year): int
    {
        $sql = "SELECT COUNT(*) as cnt 
                 FROM items
                WHERE strftime('%Y', datetime(published, 'unixepoch')) = ?";
        return (int) $this->db->queryValue($sql, [$year]);
    }

    public function feedsWithNoPosts(int $year): int
    {
        $sql = "SELECT COUNT(f.feedid)
                  FROM feeds f LEFT JOIN items i 
                    ON f.feedid = i.feedid
                   AND strftime('%Y', datetime(i.published, 'unixepoch')) = ?
                 WHERE i.itemid IS NULL
                  AND errors = 0";
        return $this->db->queryValue($sql, [$year]);
    }

    public function lastYearFeedsWithNoPosts(int $year): int
    {
        $sql = "SELECT COUNT(f.feedid)
                  FROM feeds f LEFT JOIN items i
                    ON f.feedid = i.feedid
                   AND strftime('%Y', datetime(i.published, 'unixepoch')) = ?
                 WHERE i.itemid IS NULL
                   AND strftime('%Y', datetime(f.added, 'unixepoch')) = ?
                   AND errors = 0";
        return (int) $this->db->queryValue($sql, [$year, $year - 1]);
    }

    public function thisYearsFeedsWithErrors(int $year): int
    {
        $sql = "SELECT COUNT(feedid)
                  FROM feeds 
                 WHERE errors > 0
                   AND strftime('%Y', datetime(added, 'unixepoch')) = ?";
        return (int) $this->db->queryValue($sql, [$year]);
    }

    public function overallFeedsWithErrors(): int
    {
        $sql = "SELECT COUNT(*)
                  FROM feeds 
                 WHERE errors > 0";
        return (int) $this->db->queryValue($sql);
    }

}
