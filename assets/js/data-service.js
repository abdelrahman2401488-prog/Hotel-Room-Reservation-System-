(function (HRS) {
  'use strict';

  var settingsCache = HRS.mockData.settings;
  var pricingRulesCache = HRS.mockData.pricing_rules || [];
  var seedPromise = null;

  // NFR-5: the CSRF token that includes/header.php wrote into the page.
  HRS.csrfToken = function () {
    var meta = document.querySelector('meta[name="csrf-token"]');
    return meta ? meta.getAttribute('content') : '';
  };

  function apiRaw(action, payload) {
    return fetch(HRS.config.baseUrl + 'api.php?action=' + encodeURIComponent(action), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': HRS.csrfToken() },
      body: JSON.stringify(payload || {})
    }).then(function (response) {
      return response.json().catch(function () {
        throw new Error('The server returned an invalid response.');
      }).then(function (result) {
        if (!response.ok || !result.ok) {
          var error = new Error(result.error || 'Database request failed.');
          Object.keys(result).forEach(function (key) {
            if (key !== 'ok' && key !== 'error') error[key] = result[key];
          });
          throw error;
        }
        return result.data;
      });
    });
  }

  function ensureSeed() {
    if (!seedPromise) {
      seedPromise = apiRaw('seed', { mock: HRS.mockData }).then(function () {
        return Promise.all([
          apiRaw('getSettings', {}),
          apiRaw('getPricingRules', {})
        ]);
      }).then(function (results) {
        settingsCache = results[0];
        pricingRulesCache = results[1];
      });
    }
    return seedPromise;
  }

  function api(action, payload) {
    return ensureSeed().then(function () { return apiRaw(action, payload); });
  }

  function clone(value) {
    return value === undefined ? undefined : JSON.parse(JSON.stringify(value));
  }

  var pricing = {
    rules: { max_advance_days: 365, max_nights: 30 },

    rulesFor: function (roomType, night, rules) {
      return (rules || pricingRulesCache).filter(function (rule) {
        return rule.is_active && (rule.room_type === 'all' || rule.room_type === roomType) &&
          night >= rule.start_date && night <= rule.end_date;
      });
    },

    quote: function (room, checkIn, checkOut, rules) {
      var nights = HRS.date.diffDays(checkIn, checkOut);
      if (!room || !checkIn || !checkOut || nights <= 0) return { nights: 0, total: 0 };
      var base = Number(room.price_per_night);
      var nightly = HRS.date.eachNight(checkIn, checkOut).map(function (night) {
        var percent = pricing.rulesFor(room.room_type, night, rules).reduce(function (sum, rule) {
          return sum + Number(rule.adjustment_percent);
        }, 0);
        return { date: night, rate: Math.round(base * (1 + percent / 100) * 100) / 100, percent: percent };
      });
      var subtotal = base * nights;
      var adjusted = nightly.reduce(function (sum, item) { return sum + item.rate; }, 0);
      var adjustments = Math.round((adjusted - subtotal) * 100) / 100;
      var serviceFee = Math.round(adjusted * Number(settingsCache.service_rate) * 100) / 100;
      var tax = Math.round((adjusted + serviceFee) * Number(settingsCache.tax_rate) * 100) / 100;
      return {
        nights: nights,
        nightly: nightly,
        base_rate: base,
        average_rate: base,
        subtotal: subtotal,
        adjustments: adjustments,
        service_rate: Number(settingsCache.service_rate),
        service_fee: serviceFee,
        tax_rate: Number(settingsCache.tax_rate),
        tax: tax,
        total: Math.round((adjusted + serviceFee + tax) * 100) / 100
      };
    },

    validateStay: function (checkIn, checkOut, options) {
      options = options || {};
      var today = HRS.date.today();
      var latest = HRS.date.addDays(today, pricing.rules.max_advance_days);
      if (!HRS.date.parse(checkIn) || !HRS.date.parse(checkOut)) return { field: 'check_in_date', message: 'Enter valid stay dates.' };
      if (!options.allowPastCheckIn && checkIn < today) return { field: 'check_in_date', message: 'Check-in cannot be in the past.' };
      if (checkIn > latest) return { field: 'check_in_date', message: 'Bookings can be made up to 365 days in advance.' };
      if (checkOut <= checkIn) return { field: 'check_out_date', message: 'Check-out must be after check-in.' };
      if (HRS.date.diffDays(checkIn, checkOut) > pricing.rules.max_nights) return { field: 'check_out_date', message: 'Stays are limited to 30 nights.' };
      return null;
    },

    cancellation: function (reservation) {
      var checkIn = HRS.date.parse(reservation.check_in_date);
      checkIn.setHours(Number(settingsCache.check_in_time.split(':')[0]));
      var hours = (checkIn - new Date()) / 3600000;
      var nights = Math.max(1, HRS.date.diffDays(reservation.check_in_date, reservation.check_out_date));
      var free = hours >= Number(settingsCache.free_cancellation_hours);
      var fee = free ? 0 : Math.round(Number(reservation.total_price) / nights * 100) / 100;
      var paid = reservation.payment_status === 'paid';
      return {
        hours_until_check_in: Math.round(hours),
        free_cancellation: free,
        cancellation_fee: fee,
        refund_amount: paid ? Math.max(0, Math.round((Number(reservation.total_price) - fee) * 100) / 100) : 0,
        paid: paid
      };
    }
  };

  HRS.pricing = pricing;
  Object.defineProperty(HRS, 'settings', {
    configurable: true,
    get: function () { return clone(settingsCache); }
  });

  HRS.data = {
    getSettings: function () {
      return api('getSettings', {}).then(function (value) { settingsCache = value; return value; });
    },
    saveSettings: function (data) {
      return api('saveSettings', data).then(function (value) { settingsCache = value; return value; });
    },
    currencies: function () { return Promise.resolve(['EGP', 'USD', 'EUR']); },
    getActivityLog: function (filters) { return api('getActivityLog', filters || {}); },
    getLoginLock: function () { return api('getLoginLock', {}); },

    getRooms: function (filters) { return api('getRooms', filters || {}); },
    getRoom: function (id) { return api('getRoom', { id: id }); },
    saveRoom: function (data) { return api('saveRoom', data); },
    deleteRoom: function (id) { return api('deleteRoom', { id: id }); },
    updateRoomStatus: function (id, status) { return api('updateRoomStatus', { id: id, status: status }); },

    getRoomTypes: function () { return api('getRoomTypes', {}); },
    saveRoomTypeRate: function (roomType, basePrice, applyToRooms) {
      return api('saveRoomTypeRate', { roomType: roomType, basePrice: basePrice, applyToRooms: applyToRooms });
    },
    getPricingRules: function () {
      return api('getPricingRules', {}).then(function (rules) { pricingRulesCache = rules; return rules; });
    },
    savePricingRule: function (data) {
      return api('savePricingRule', { rule: data }).then(function (rule) {
        return api('getPricingRules', {}).then(function (rules) { pricingRulesCache = rules; return rule; });
      });
    },
    togglePricingRule: function (id) {
      return api('togglePricingRule', { id: id }).then(function (rule) {
        return api('getPricingRules', {}).then(function (rules) { pricingRulesCache = rules; return rule; });
      });
    },
    deletePricingRule: function (id) {
      return api('deletePricingRule', { id: id }).then(function (value) {
        return api('getPricingRules', {}).then(function (rules) { pricingRulesCache = rules; return value; });
      });
    },
    quote: function (roomId, checkIn, checkOut) {
      return api('quote', { roomId: roomId, checkIn: checkIn, checkOut: checkOut });
    },
    isAvailable: function (roomId, checkIn, checkOut, excludeReservationId) {
      return api('isAvailable', { roomId: roomId, checkIn: checkIn, checkOut: checkOut, excludeReservationId: excludeReservationId });
    },

    getReservations: function (filters) { return api('getReservations', filters || {}); },
    getReservation: function (refOrId) { return api('getReservation', { refOrId: refOrId }); },
    findReservation: function (reference, email) { return api('findReservation', { reference: reference, email: email }); },
    createReservation: function (data) { return api('createReservation', data); },
    updateReservation: function (refOrId, changes) {
      return api('updateReservation', { refOrId: refOrId, changes: changes });
    },
    cancelReservation: function (refOrId, reason) {
      return api('cancelReservation', { refOrId: refOrId, reason: reason });
    },
    setReservationStatus: function (refOrId, status, extra) {
      return api('setReservationStatus', { refOrId: refOrId, status: status, extra: extra });
    },

    getPayments: function () { return api('getPayments', {}); },
    getPaymentForReservation: function (reservationId) {
      return api('getPaymentForReservation', { reservationId: reservationId });
    },
    recordPayment: function (refOrId, details) {
      return api('recordPayment', { refOrId: refOrId, details: details });
    },

    getReviews: function (filters) { return api('getReviews', filters || {}); },
    addReview: function (data) { return api('addReview', data); },
    setReviewStatus: function (id, status) { return api('setReviewStatus', { id: id, status: status }); },

    getServiceRequests: function () { return api('getServiceRequests', {}); },
    saveServiceRequest: function (data) { return api('saveServiceRequest', data); },
    updateServiceRequest: function (id, changes) {
      return api('updateServiceRequest', { id: id, changes: changes });
    },

    getComplaints: function () { return api('getComplaints', {}); },
    saveComplaint: function (data) { return api('saveComplaint', data); },
    updateComplaint: function (id, changes) {
      return api('updateComplaint', { id: id, changes: changes });
    },

    authenticate: function (email, password) {
      return api('authenticate', { email: email, password: password });
    },
    getUser: function (userId) { return api('getUser', { user_id: userId }); },
    createUser: function (data) { return api('createUser', data); },
    resetDemoData: function () {
      seedPromise = null;
      return apiRaw('resetDemoData', { mock: HRS.mockData }).then(function (value) {
        return Promise.all([apiRaw('getSettings', {}), apiRaw('getPricingRules', {})]);
      }).then(function (results) {
        settingsCache = results[0];
        pricingRulesCache = results[1];
        return true;
      });
    }
  };
})(window.HRS);
