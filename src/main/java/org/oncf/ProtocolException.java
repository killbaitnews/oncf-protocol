package org.oncf;

public class ProtocolException extends RuntimeException {
  public final int http;
  public final String code;

  public ProtocolException(int http, String code) {
    super(code);
    this.http = http;
    this.code = code;
  }

  public static ProtocolException invalid() {
    return new ProtocolException(400, "invalid_request");
  }
}
