/* Included by libcups on the testbench appliance. The host policy compiler
 * publishes only typed, exact IPP grants in this root-owned runtime file. */
#include <stdint.h>
#include <arpa/inet.h>
#include <sys/stat.h>

#define TESTBENCH_DESTINATIONS "/run/testbench-print/destinations"

static int64_t
testbench_now(void)
{
  struct timespec now;
  if (clock_gettime(CLOCK_MONOTONIC, &now) < 0)
    return (-1);
  return ((int64_t)now.tv_sec * 1000 + now.tv_nsec / 1000000);
}

static int
testbench_grant(http_t *http)
{
  char line[1200];
  struct stat metadata;
  int fd = open(TESTBENCH_DESTINATIONS, O_RDONLY | O_CLOEXEC | O_NOFOLLOW | O_NONBLOCK);
  FILE *file;
  int matched = 0;

  if (fd < 0)
    return (0);
  if (fstat(fd, &metadata) < 0 || !S_ISREG(metadata.st_mode) || metadata.st_uid != 0 ||
      (metadata.st_mode & 022) || metadata.st_size > 16384 || (file = fdopen(fd, "r")) == NULL)
  {
    close(fd);
    return (0);
  }
  while (fgets(line, sizeof(line), file))
  {
    int duration;
    unsigned long limit;
    char queue[65], uri[1024], end;

    if (sscanf(line, "%d %lu %64s %1023s%c", &duration, &limit, queue, uri, &end) != 5 || end != '\n' ||
        duration < 1 || duration > 30000 || limit < 1 || limit > 67108864)
    {
      matched = 0;
      break;
    }
    if (!strcmp(queue, http->testbench_queue) && !strcmp(uri, http->testbench_uri))
    {
      http->testbench_duration = duration;
      http->testbench_limit = limit;
      matched = 1;
    }
  }
  if (ferror(file))
    matched = 0;
  fclose(file);
  return (matched);
}

/* Check both halves of the pinned TCP endpoint before starting TLS or IPP. */
static int
testbench_peer(http_t *http)
{
  struct sockaddr_in peer;
  socklen_t length = sizeof(peer);
  return (getpeername(http->fd, (struct sockaddr *)&peer, &length) == 0 &&
          length == sizeof(peer) && peer.sin_family == AF_INET &&
          peer.sin_port == htons(http->testbench_port) &&
          peer.sin_addr.s_addr == http->testbench_address.s_addr);
}

static int
testbench_remaining(http_t *http)
{
  int64_t now = testbench_now();
  return (now < 0 || now >= http->testbench_deadline ? 0 : (int)(http->testbench_deadline - now));
}

static int
testbench_timeout(http_t *http, void *data)
{
  (void)data;
  return (testbench_remaining(http) > 0);
}

static int
testbench_fail(http_t *http, int code)
{
  if (http->fd >= 0)
    shutdown(http->fd, SHUT_RDWR);
  http->error = errno = code;
  http->status = HTTP_STATUS_ERROR;
  return (-1);
}

static int
testbench_ipp_response(http_t *http, int status)
{
  return (status == 100 || status == 200 ? 0 : testbench_fail(http, EPROTO));
}

http_t *
httpCreateTestbenchPrinter(const char *queue, const char *uri)
{
  char scheme[8], credentials[2], host[INET_ADDRSTRLEN], path[1024], canonical[INET_ADDRSTRLEN];
  http_addrlist_t pinned;
  struct in_addr address;
  http_t *http;
  int port;
  if (!queue || !*queue || strlen(queue) >= 65 || !uri || strlen(uri) >= 1024 ||
      httpSeparateURI(HTTP_URI_CODING_NONE, uri, scheme, sizeof(scheme), credentials, sizeof(credentials),
                      host, sizeof(host), &port, path, sizeof(path)) != HTTP_URI_STATUS_OK ||
      credentials[0] || (strcmp(scheme, "ipp") && strcmp(scheme, "ipps")) ||
      inet_pton(AF_INET, host, &address) != 1 || !inet_ntop(AF_INET, &address, canonical, sizeof(canonical)) ||
      strcmp(host, canonical) || port < 1 || port > 65535 || path[0] != '/')
    return (NULL);
  memset(&pinned, 0, sizeof(pinned));
  pinned.addr.ipv4.sin_family = AF_INET;
  pinned.addr.ipv4.sin_addr = address;
  pinned.addr.ipv4.sin_port = htons(port);
  http = httpConnect2(host, port, &pinned, AF_INET, HTTP_ENCRYPTION_NEVER, 1, 0, NULL);
  if (!http)
    return (NULL);
  strlcpy(http->testbench_queue, queue, sizeof(http->testbench_queue));
  strlcpy(http->testbench_uri, uri, sizeof(http->testbench_uri));
  strlcpy(http->testbench_path, path, sizeof(http->testbench_path));
  http->testbench_address = address;
  http->testbench_port = port;
  http->testbench_tls = !strcmp(scheme, "ipps");
  http->encryption = http->testbench_tls ? HTTP_ENCRYPTION_ALWAYS : HTTP_ENCRYPTION_NEVER;
  if (!testbench_grant(http))
  {
    httpClose(http);
    return (NULL);
  }
  return (http);
}
