/**
 * PosPage.vue — Customer create / quick add form and the customer list for the picker.
 * Moved verbatim out of PosPage.vue (Options API mixin, so `this` is the POS
 * page exactly as before). Keep behaviour changes out of moves.
 */
import NProgress from "../../../pos-compat/nprogress";
import axios from "../../../pos-compat/axios";

export default {
  methods: {
    Submit_Customer() {
      NProgress.start();
      NProgress.set(0.1);
      this.$refs.Create_Customer && this.$refs.Create_Customer.validate().then(success => {
        if (!success) {
          NProgress.done();
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else if (!this.client.phone || !this.client.phone.trim()) {
          NProgress.done();
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
        } else if (this.phone_duplicate) {
          NProgress.done();
          this.makeToast(
            "danger",
            this.$t("Phone_Already_Registered"),
            this.$t("Failed")
          );
        } else {
          this.Create_Client();
        }
      }).catch(() => {
        // Fallback when ref not present in new design
        NProgress.done();
      });
    },
    Create_Client() {
      axios
        .post("clients", {
          name: this.client.name,
          email: this.client.email,
          phone: this.client.phone,
          tax_number: this.client.tax_number,
          country: this.client.country,
          city: this.client.city,
          adresse: this.client.adresse,
          is_royalty_eligible: this.client.is_royalty_eligible
        })
        .then(response => {
          NProgress.done();
          const newClient = response.data;
          this.clients.push({
            id: newClient.id,
            name: newClient.name,
          });
          this.selectedClientId = newClient.id;
          this.client_name = newClient.name;
          this.onClientSelected(newClient.id);
          this.makeToast(
            "success",
            this.$t("Successfully_Created"),
            this.$t("Success")
          );
          this.Get_Client_Without_Paginate();
          this.$bvModal.hide("New_Customer");
        })
        .catch(() => {
          NProgress.done();
          this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
        });
    },
    Submit_Quick_Add_Customer() {
      NProgress.start();
      NProgress.set(0.1);
      this.SubmitProcessing = true;
      this.$refs.Quick_Add_Customer_Form && this.$refs.Quick_Add_Customer_Form.validate().then(success => {
        if (!success) {
          NProgress.done();
          this.SubmitProcessing = false;
          this.makeToast(
            "danger",
            this.$t("Please_fill_the_form_correctly"),
            this.$t("Failed")
          );
          return;
        }
        if (this.phone_duplicate) {
          NProgress.done();
          this.SubmitProcessing = false;
          this.makeToast(
            "danger",
            this.$t("Phone_Already_Registered"),
            this.$t("Failed")
          );
          return;
        }
        axios
          .post("clients", {
            name: this.client.name,
            email: this.client.email || '',
            phone: this.client.phone || '',
            tax_number: this.client.tax_number || '',
            country: this.client.country || '',
            city: this.client.city || '',
            adresse: this.client.adresse || '',
            is_royalty_eligible: this.client.is_royalty_eligible || false
          })
          .then(response => {
            const newClient = response.data;

            // If there are custom field values from the quick-add form, persist them
            const clientId = newClient.id || newClient.client?.id;
            const hasCustoms = clientId && this.quickAddCustomFieldValues && Object.keys(this.quickAddCustomFieldValues).length > 0;

            const afterCustoms = () => {
              NProgress.done();
              this.SubmitProcessing = false;
              this.clients.push({
                id: newClient.id,
                name: newClient.name,
                phone: newClient.phone || '',
              });
              this.selectedClientId = newClient.id;
              this.client_name = newClient.name;
              this.onClientSelected(newClient.id);
              this.makeToast(
                "success",
                this.$t("Successfully_Created"),
                this.$t("Success")
              );
              this.Get_Client_Without_Paginate();
              this.$bvModal.hide("Quick_Add_Customer");
              this.reset_Form_client();
              this.quickAddCustomFieldValues = {};
            };

            if (hasCustoms) {
              axios.post("custom-field-values", {
                entity_type: "App\\Models\\Client",
                entity_id: clientId,
                values: this.quickAddCustomFieldValues
              }).then(afterCustoms).catch(() => afterCustoms());
            } else {
              afterCustoms();
            }
          })
          .catch(() => {
            NProgress.done();
            this.SubmitProcessing = false;
            this.makeToast("danger", this.$t("InvalidData"), this.$t("Failed"));
          });
      });
    },
    New_Client() {
      this.reset_Form_client();
      this.$bvModal.show("New_Customer");
    },
    Quick_Add_Client() {
      this.reset_Form_client();
      this.$bvModal.show("Quick_Add_Customer");
    },
    reset_Form_client() {
      this.phone_duplicate = false;
      if (this.phone_check_timer) {
        clearTimeout(this.phone_check_timer);
        this.phone_check_timer = null;
      }
      this.client = {
        id: "",
        name: "",
        email: "",
        phone: "",
        country: "",
        city: "",
        tax_number: "",
        adresse: "",
        is_royalty_eligible: false
      };
    },

    //------------- Phone duplicate check (debounced)
    onPhoneChanged() {
      if (this.phone_check_timer) {
        clearTimeout(this.phone_check_timer);
      }
      const phone = (this.client.phone || "").trim();
      if (!phone) {
        this.phone_duplicate = false;
        return;
      }
      this.phone_check_timer = setTimeout(() => {
        axios
          .get("check_phone_duplicate", {
            params: { phone, type: "client" }
          })
          .then(response => {
            this.phone_duplicate = !!response.data.exists;
          })
          .catch(() => {
            this.phone_duplicate = false;
          });
      }, 400);
    },
    Get_Client_Without_Paginate() {
      axios
        .get("get_clients_without_paginate")
        .then(({ data }) => (this.clients = data));
    },
  },
};
