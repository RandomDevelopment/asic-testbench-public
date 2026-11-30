/* Offline test of the policy grant and peer checks used in the appliance CUPS patch. */
#define _GNU_SOURCE
#include <assert.h>
#include <errno.h>
#include <fcntl.h>
#include <netinet/in.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/socket.h>
#include <sys/stat.h>
#include <time.h>
#include <unistd.h>

#define HTTP_URI_CODING_NONE 0
#define HTTP_URI_STATUS_OK 0
#define HTTP_ENCRYPTION_NEVER 0
#define HTTP_ENCRYPTION_ALWAYS 1
#define HTTP_STATUS_ERROR -1

typedef struct {
    struct { struct sockaddr_in ipv4; } addr;
} http_addrlist_t;

typedef struct {
    char testbench_uri[1024], testbench_path[1024], testbench_queue[65];
    struct in_addr testbench_address;
    unsigned long testbench_limit;
    int64_t testbench_deadline;
    int fd, error, status, encryption, testbench_port, testbench_tls, testbench_duration;
} http_t;

static int grant_fd;
static struct sockaddr_in connected;
static unsigned closes;
static int64_t now_ms = 100;

static int fake_open(const char *path, int flags)
{
    assert(!strcmp(path, "/run/testbench-print/destinations"));
    assert(flags & O_NOFOLLOW);
    assert(lseek(grant_fd, 0, SEEK_SET) == 0);
    return dup(grant_fd);
}

static int fake_fstat(int fd, struct stat *metadata)
{
    if (fstat(fd, metadata) != 0)
        return -1;
    metadata->st_uid = 0;
    return 0;
}

static int fake_peer(int fd, struct sockaddr *peer, socklen_t *length)
{
    assert(fd == 10 && *length == sizeof(connected));
    memcpy(peer, &connected, *length);
    return 0;
}

static int fake_shutdown(int fd, int how)
{
    assert(fd == 10 && how == SHUT_RDWR);
    closes++;
    return 0;
}

static int fake_clock(clockid_t clock, struct timespec *now)
{
    assert(clock == CLOCK_MONOTONIC);
    now->tv_sec = now_ms / 1000;
    now->tv_nsec = now_ms % 1000 * 1000000;
    return 0;
}

static int httpSeparateURI(int coding, const char *uri, char *scheme, size_t scheme_size,
                           char *credentials, size_t credentials_size, char *host, size_t host_size,
                           int *port, char *path, size_t path_size)
{
    assert(coding == 0 && scheme_size == 8 && credentials_size == 2 && host_size == 16 && path_size == 1024);
    credentials[0] = '\0';
    return sscanf(uri, "%7[a-z]://%15[^:]:%d%1023s", scheme, host, port, path) == 4 ? 0 : -1;
}

static http_t *httpConnect2(const char *host, int port, http_addrlist_t *pinned,
                            int family, int encryption, int blocking, int timeout, int *cancel)
{
    assert(port == 631 && !strcmp(host, "192.168.20.10"));
    assert(family == AF_INET && encryption == 0 && blocking && !timeout && !cancel);
    connected = pinned->addr.ipv4;
    return calloc(1, sizeof(http_t));
}

#define httpClose free
#define open fake_open
#define fstat fake_fstat
#define getpeername fake_peer
#define shutdown fake_shutdown
#define clock_gettime fake_clock
#include "../../scripts/appliance/cups-destination.h"

int main(void)
{
    const char *uri = "ipps://192.168.20.10:631/ipp/print";
    FILE *fixture = tmpfile();
    assert(fixture);
    grant_fd = fileno(fixture);
    fprintf(fixture, "30000 1048576 Office %s\n", uri);
    fflush(fixture);

    assert(!httpCreateTestbenchPrinter("Other", uri));
    assert(!httpCreateTestbenchPrinter("Office", "ipp://printer.invalid:631/ipp/print"));
    http_t *printer = httpCreateTestbenchPrinter("Office", uri);
    assert(printer && printer->encryption == HTTP_ENCRYPTION_ALWAYS);
    assert(printer->testbench_duration == 30000 && printer->testbench_limit == 1048576);
    printer->fd = 10;
    printer->testbench_deadline = 120;
    assert(testbench_peer(printer) && testbench_timeout(printer, NULL));
    connected.sin_port = htons(80);
    assert(!testbench_peer(printer));
    connected.sin_port = htons(631);
    assert(inet_pton(AF_INET, "192.168.20.11", &connected.sin_addr) == 1);
    assert(!testbench_peer(printer));
    assert(testbench_fail(printer, EACCES) == -1 && closes == 1 && printer->error == EACCES);
    assert(testbench_ipp_response(printer, 100) == 0);
    assert(testbench_ipp_response(printer, 200) == 0);
    for (int response = 201; response <= 204; response++)
    {
        unsigned posts = 0;
        unsigned prior_closes = closes;
        printer->status = response;
        /* The CUPS request loop exits on HTTP_STATUS_ERROR. */
        do
        {
            posts++;
            testbench_ipp_response(printer, response);
        }
        while (posts < 2 && printer->status != HTTP_STATUS_ERROR);
        assert(posts == 1 && closes == prior_closes + 1 && printer->error == EPROTO);
    }
    now_ms = 120;
    assert(!testbench_timeout(printer, NULL));
    assert(ftruncate(grant_fd, 0) == 0);
    assert(!testbench_grant(printer));
    httpClose(printer);
    fclose(fixture);
    return 0;
}
