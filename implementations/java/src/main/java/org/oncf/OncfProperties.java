package org.oncf;

import java.util.*;
import org.springframework.boot.context.properties.ConfigurationProperties;

@ConfigurationProperties("oncf")
public class OncfProperties {
  public static final String VERSION = "1.0.0-draft.3";
  private String domain = "localhost.example",
      keyId = "ed25519-1",
      privateKey = "",
      publicKey = "",
      adminToken = "";
  private boolean automaticFederation = true;
  private int requestsPerMinute = 600;
  private List<String> contactEmails = new ArrayList<>(),
      languages = new ArrayList<>(List.of("und"));
  private Map<String, Boolean> capabilities = new LinkedHashMap<>();
  private List<Map<String, String>> additionalPublicKeys = new ArrayList<>();

  public OncfProperties() {
    for (String c :
        List.of(
            "supports_new_comments",
            "supports_deletions",
            "supports_edits",
            "supports_vote_updates",
            "supports_images",
            "supports_videos",
            "supports_links",
            "links_to_original_comment",
            "links_to_original_website")) capabilities.put(c, true);
    capabilities.put("links_to_original_author_profile", false);
  }

  public String getDomain() {
    return domain;
  }

  public void setDomain(String v) {
    domain = v;
  }

  public String getKeyId() {
    return keyId;
  }

  public void setKeyId(String v) {
    keyId = v;
  }

  public String getPrivateKey() {
    return privateKey;
  }

  public void setPrivateKey(String v) {
    privateKey = v;
  }

  public String getPublicKey() {
    return publicKey;
  }

  public void setPublicKey(String v) {
    publicKey = v;
  }

  public String getAdminToken() {
    return adminToken;
  }

  public void setAdminToken(String v) {
    adminToken = v;
  }

  public boolean isAutomaticFederation() {
    return automaticFederation;
  }

  public void setAutomaticFederation(boolean v) {
    automaticFederation = v;
  }

  public int getRequestsPerMinute() {
    return requestsPerMinute;
  }

  public void setRequestsPerMinute(int v) {
    requestsPerMinute = v;
  }

  public List<String> getContactEmails() {
    return contactEmails;
  }

  public void setContactEmails(List<String> v) {
    contactEmails = v;
  }

  public List<String> getLanguages() {
    return languages;
  }

  public void setLanguages(List<String> v) {
    languages = v;
  }

  public Map<String, Boolean> getCapabilities() {
    return capabilities;
  }

  public void setCapabilities(Map<String, Boolean> v) {
    capabilities.putAll(v);
  }

  public List<Map<String, String>> getAdditionalPublicKeys() {
    return additionalPublicKeys;
  }

  public void setAdditionalPublicKeys(List<Map<String, String>> v) {
    additionalPublicKeys = v;
  }
}
