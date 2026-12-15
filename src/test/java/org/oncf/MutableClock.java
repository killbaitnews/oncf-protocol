package org.oncf;

import java.time.*;

class MutableClock extends Clock {
  Instant value = Instant.parse("2026-12-15T10:00:01Z");

  void reset() {
    value = Instant.parse("2026-12-15T10:00:01Z");
  }

  void advance(Duration d) {
    value = value.plus(d);
  }

  @Override
  public ZoneId getZone() {
    return ZoneOffset.UTC;
  }

  @Override
  public Clock withZone(ZoneId zone) {
    return this;
  }

  @Override
  public Instant instant() {
    return value;
  }
}
