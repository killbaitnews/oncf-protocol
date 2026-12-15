package org.oncf;

import java.io.*;
import java.net.*;
import java.util.*;
import org.apache.hc.client5.http.DnsResolver;
import org.apache.hc.client5.http.classic.methods.*;
import org.apache.hc.client5.http.impl.classic.HttpClients;
import org.apache.hc.client5.http.impl.io.PoolingHttpClientConnectionManagerBuilder;
import org.apache.hc.core5.http.ContentType;
import org.apache.hc.core5.http.io.entity.ByteArrayEntity;
import org.apache.hc.core5.util.Timeout;
import org.springframework.stereotype.Component;

/**
 * Resolve and validate at connection time, preserving hostname TLS checks. Redirects are refused.
 */
@Component
public class PublicHttp {
  public record Reply(int status, Map<String, List<String>> headers, byte[] body) {}

  public static boolean publicAddress(InetAddress a) {
    byte[] b = a.getAddress();
    if (a.isAnyLocalAddress()
        || a.isLoopbackAddress()
        || a.isLinkLocalAddress()
        || a.isSiteLocalAddress()
        || a.isMulticastAddress()) return false;
    if (b.length == 4) {
      int x = b[0] & 255, y = b[1] & 255;
      return !(x == 0
          || x == 10
          || x == 127
          || x >= 224
          || (x == 100 && y >= 64 && y <= 127)
          || (x == 169 && y == 254)
          || (x == 172 && y >= 16 && y <= 31)
          || (x == 192 && (y == 0 || y == 168))
          || (x == 198 && (y == 18 || y == 19))
          || (x == 198 && y == 51)
          || (x == 203 && y == 0));
    }
    return (b[0] & 0xe0) == 0x20
        && !((b[0] & 255) == 0x20
            && (b[1] & 255) == 1
            && (b[2] & 255) == 0x0d
            && (b[3] & 255) == 0xb8);
  }

  public Reply exchange(String method, URI uri, Map<String, String> headers, byte[] body) {
    Validation.https(uri.toString());
    if (uri.getRawQuery() != null || uri.getRawFragment() != null)
      throw ProtocolException.invalid();
    var manager =
        PoolingHttpClientConnectionManagerBuilder.create()
            .setDnsResolver(
                new DnsResolver() {
                  public InetAddress[] resolve(String host) throws UnknownHostException {
                    InetAddress[] addresses = InetAddress.getAllByName(host);
                    for (InetAddress a : addresses)
                      if (!publicAddress(a))
                        throw new UnknownHostException("Non-public destination");
                    return addresses;
                  }

                  public String resolveCanonicalHostname(String host) throws UnknownHostException {
                    return host;
                  }
                })
            .setDefaultConnectionConfig(
                org.apache.hc.client5.http.config.ConnectionConfig.custom()
                    .setConnectTimeout(Timeout.ofSeconds(10))
                    .setSocketTimeout(Timeout.ofSeconds(15))
                    .build())
            .build();
    try (var client =
        HttpClients.custom()
            .setConnectionManager(manager)
            .disableRedirectHandling()
            .disableAutomaticRetries()
            .setDefaultRequestConfig(
                org.apache.hc.client5.http.config.RequestConfig.custom()
                    .setResponseTimeout(Timeout.ofSeconds(15))
                    .build())
            .build()) {
      HttpUriRequestBase request = new HttpUriRequestBase(method, uri);
      headers.forEach(request::setHeader);
      if (body != null) request.setEntity(new ByteArrayEntity(body, ContentType.APPLICATION_JSON));
      return client.execute(
          request,
          response -> {
            Map<String, List<String>> h = new TreeMap<>(String.CASE_INSENSITIVE_ORDER);
            for (var v : response.getHeaders())
              h.computeIfAbsent(v.getName(), k -> new ArrayList<>()).add(v.getValue());
            if (response.getEntity() == null) throw new IOException("Empty response");
            byte[] bytes = response.getEntity().getContent().readNBytes(1048577);
            if (bytes.length > 1048576) throw new IOException("Oversize response");
            if (response.getCode() >= 300 && response.getCode() < 400)
              throw new IOException("Redirect refused");
            return new Reply(response.getCode(), h, bytes);
          });
    } catch (IOException e) {
      throw new ProtocolException(503, "service_unavailable");
    }
  }
}
