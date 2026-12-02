// Copyright 2026 The frp Authors
//
// Licensed under the Apache License, Version 2.0 (the "License");
// you may not use this file except in compliance with the License.
// You may obtain a copy of the License at
//
//     http://www.apache.org/licenses/LICENSE-2.0
//
// Unless required by applicable law or agreed to in writing, software
// distributed under the License is distributed on an "AS IS" BASIS,
// WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
// See the License for the specific language governing permissions and
// limitations under the License.

package server

import (
	"testing"
	"time"
)

// jitteredInterval must stay within ±20% of the base interval.
func TestJitteredIntervalBounds(t *testing.T) {
	base := 30 * time.Second
	lo := time.Duration(float64(base) * 0.79)
	hi := time.Duration(float64(base) * 1.21)

	for i := 0; i < 1000; i++ {
		got := jitteredInterval(base)
		if got < lo || got > hi {
			t.Fatalf("jitteredInterval(%s) = %s, want within [%s, %s]", base, got, lo, hi)
		}
	}
}

// Jitter must actually vary: a thousand draws must produce more than one
// distinct value (guards against a future regression that makes the
// jitter a no-op while the bounds test still passes).
func TestJitteredIntervalVaries(t *testing.T) {
	base := 30 * time.Second
	seen := map[time.Duration]bool{}
	for i := 0; i < 1000; i++ {
		seen[jitteredInterval(base)] = true
	}
	if len(seen) < 10 {
		t.Fatalf("jitteredInterval produced only %d distinct values, expected >= 10", len(seen))
	}
}

func TestNextReportInterval(t *testing.T) {
	base := 30 * time.Second

	tests := []struct {
		name        string
		failures    int
		want        time.Duration
		wantJitter  bool
	}{
		{name: "success uses jittered base", failures: 0, want: 0, wantJitter: true},
		{name: "negative failures treated as success", failures: -3, want: 0, wantJitter: true},
		{name: "1 failure doubles", failures: 1, want: 60 * time.Second},
		{name: "2 failures quadruples", failures: 2, want: 120 * time.Second},
		{name: "3 failures 8x", failures: 3, want: 240 * time.Second},
		{name: "4 failures 16x", failures: 4, want: 480 * time.Second},
		{name: "5 failures capped at maxReportBackoff", failures: 5, want: maxReportBackoff},
		{name: "100 failures still capped", failures: 100, want: maxReportBackoff},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			got := nextReportInterval(base, tt.failures)
			if tt.wantJitter {
				lo := time.Duration(float64(base) * 0.79)
				hi := time.Duration(float64(base) * 1.21)
				if got < lo || got > hi {
					t.Fatalf("nextReportInterval(base, %d) = %s, want jittered within [%s, %s]",
						tt.failures, got, lo, hi)
				}
				return
			}
			if got != tt.want {
				t.Fatalf("nextReportInterval(base, %d) = %s, want %s", tt.failures, got, tt.want)
			}
		})
	}
}

// A very large base interval must never overflow into a negative or zero
// backoff (which would spin the timer hot). The cap applies only to the
// failure backoff, not to a legitimately configured long base interval.
func TestNextReportIntervalNoOverflow(t *testing.T) {
	base := 24 * time.Hour

	// Success path: jittered base, never capped, never out of bounds.
	got := nextReportInterval(base, 0)
	lo := time.Duration(float64(base) * 0.79)
	hi := time.Duration(float64(base) * 1.21)
	if got < lo || got > hi {
		t.Fatalf("nextReportInterval(%s, 0) = %s, want jittered within [%s, %s]", base, got, lo, hi)
	}

	for failures := 1; failures <= 64; failures++ {
		got := nextReportInterval(base, failures)
		if got <= 0 {
			t.Fatalf("nextReportInterval(%s, %d) = %s, want positive", base, failures, got)
		}
		if got > maxReportBackoff {
			t.Fatalf("nextReportInterval(%s, %d) = %s, want <= %s", base, failures, got, maxReportBackoff)
		}
	}
}
