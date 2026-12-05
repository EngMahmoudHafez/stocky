/**
 * PosPage.vue — The pop-up calculator in the POS header.
 * Moved verbatim out of PosPage.vue (Options API mixin, so `this` is the POS
 * page exactly as before). Keep behaviour changes out of moves.
 */

export default {
  methods: {
    // ===== Calculator =====
    openCalculator() {
      this.calcClear();
      this.$bvModal.show('pos_calculator');
    },
    calcClear() {
      this.calc.display = '0';
      this.calc.expression = '';
      this.calc.operator = null;
      this.calc.operand = null;
      this.calc.waiting = false;
    },
    calcDigit(d) {
      if (this.calc.waiting) {
        this.calc.display = d;
        this.calc.waiting = false;
      } else {
        this.calc.display = this.calc.display === '0' ? d : this.calc.display + d;
      }
    },
    calcDot() {
      if (this.calc.waiting) {
        this.calc.display = '0.';
        this.calc.waiting = false;
      } else if (!this.calc.display.includes('.')) {
        this.calc.display += '.';
      }
    },
    calcBackspace() {
      if (this.calc.waiting) return;
      this.calc.display = this.calc.display.length > 1
        ? this.calc.display.slice(0, -1)
        : '0';
    },
    calcPercent() {
      this.calc.display = this.calcFormat(parseFloat(this.calc.display) / 100);
    },
    calcCompute(a, b, op) {
      switch (op) {
        case '+': return a + b;
        case '-': return a - b;
        case '*': return a * b;
        case '/': return b === 0 ? 0 : a / b;
        default: return b;
      }
    },
    calcFormat(n) {
      if (!isFinite(n)) return '0';
      // Trim floating-point noise, keep up to 10 significant digits.
      return parseFloat(n.toPrecision(12)).toString();
    },
    calcOperator(op) {
      const current = parseFloat(this.calc.display);
      if (this.calc.operator && !this.calc.waiting) {
        const result = this.calcCompute(this.calc.operand, current, this.calc.operator);
        this.calc.operand = result;
        this.calc.display = this.calcFormat(result);
      } else {
        this.calc.operand = current;
      }
      this.calc.operator = op;
      this.calc.waiting = true;
      const sym = { '+': '+', '-': '−', '*': '×', '/': '÷' }[op];
      this.calc.expression = this.calcFormat(this.calc.operand) + ' ' + sym;
    },
    calcEquals() {
      if (this.calc.operator === null) return;
      const current = parseFloat(this.calc.display);
      const result = this.calcCompute(this.calc.operand, current, this.calc.operator);
      this.calc.expression = '';
      this.calc.display = this.calcFormat(result);
      this.calc.operand = null;
      this.calc.operator = null;
      this.calc.waiting = true;
    },
  },
};
