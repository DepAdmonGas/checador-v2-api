#define _GNU_SOURCE
#include <dlfcn.h>
#include <stdlib.h>
#include <time.h>
#include <sys/time.h>

static int test_epoch(time_t *epoch)
{
    const char *value = getenv("CHECADOR_TEST_CLOCK_EPOCH");
    char *end = NULL;
    long long parsed;
    if (value == NULL || *value == '\0') return 0;
    parsed = strtoll(value, &end, 10);
    if (end == value || *end != '\0' || parsed < 1) return 0;
    *epoch = (time_t)parsed;
    return 1;
}

int clock_gettime(clockid_t clock_id, struct timespec *value)
{
    static int (*real_clock_gettime)(clockid_t, struct timespec *);
    time_t epoch;
    if (real_clock_gettime == NULL) real_clock_gettime = dlsym(RTLD_NEXT, "clock_gettime");
    if (test_epoch(&epoch) && (clock_id == CLOCK_REALTIME
#ifdef CLOCK_REALTIME_COARSE
        || clock_id == CLOCK_REALTIME_COARSE
#endif
    )) {
        value->tv_sec = epoch;
        value->tv_nsec = 0;
        return 0;
    }
    return real_clock_gettime(clock_id, value);
}

int gettimeofday(struct timeval *value, void *timezone)
{
    static int (*real_gettimeofday)(struct timeval *, void *);
    time_t epoch;
    if (real_gettimeofday == NULL) real_gettimeofday = dlsym(RTLD_NEXT, "gettimeofday");
    if (test_epoch(&epoch) && value != NULL) {
        value->tv_sec = epoch;
        value->tv_usec = 0;
        return 0;
    }
    return real_gettimeofday(value, timezone);
}

time_t time(time_t *value)
{
    static time_t (*real_time)(time_t *);
    time_t epoch;
    if (test_epoch(&epoch)) {
        if (value != NULL) *value = epoch;
        return epoch;
    }
    if (real_time == NULL) real_time = dlsym(RTLD_NEXT, "time");
    return real_time(value);
}
